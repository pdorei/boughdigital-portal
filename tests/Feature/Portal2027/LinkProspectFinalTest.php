<?php

namespace Tests\Feature\Portal2027;

use App\Enums\McpScope;
use App\Models\Client;
use App\Models\LinkRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** The list of websites that may link to clients, and the links they gave. */
class LinkProspectFinalTest extends TestCase
{
    use CallsMcpTools, CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function prospect(array $data = [], string $role = 'team_leader'): int
    {
        return $this->as($role)->postJson($this->url('links'), ['website' => 'https://www.Garden.example/blog', 'industry' => 'Gardening', 'authority' => 45, 'location' => 'Sydney', 'contact_email' => 'editor@garden.example', ...$data])->assertCreated()->json('data.id');
    }

    private function found(string $query = ''): array
    {
        return array_column($this->getJson($this->url("links$query"))->assertOk()->json('data'), 'website');
    }

    public function test_websites_are_found_by_industry_authority_location_and_links(): void
    {
        $garden = $this->prospect();
        $this->prospect(['website' => 'law.example', 'industry' => 'Law', 'authority' => 70, 'location' => 'Perth']);
        $this->prospect(['website' => 'unknown.example', 'authority' => null]);
        $this->postJson($this->url("links/$garden/links"), ['client_id' => $this->account->id, 'link_url' => 'https://garden.example/post', 'link_type' => 'Guest post'])->assertCreated()->assertJsonPath('data.client.id', $this->account->id);

        $this->assertSame(['law.example', 'garden.example', 'unknown.example'], $this->found());
        $this->assertSame(['law.example'], $this->found('?authority_min=50'));
        $this->assertSame(['garden.example', 'unknown.example'], $this->found('?industry=garden'));
        $this->assertSame(['law.example'], $this->found('?location=perth'));
        $this->assertSame(['law.example'], $this->found('?search=LAW'));
        $this->assertSame([], $this->found('?search=%25'));
        $this->assertSame(['garden.example'], $this->found('?has_given_link=1'));
        $this->assertSame(['law.example', 'unknown.example'], $this->found('?has_given_link=0'));
        $this->getJson($this->url('links?authority_min=101'))->assertUnprocessable();
    }

    public function test_wrong_and_double_entries_are_refused(): void
    {
        $id = $this->prospect();
        foreach ([['website' => 'garden.example'], ['website' => 'not a website'], ['website' => 'a.example', 'authority' => 101]] as $wrong) {
            $this->postJson($this->url('links'), $wrong)->assertUnprocessable();
        }
        $link = ['client_id' => $this->account->id, 'link_url' => 'https://blog.garden.example/post', 'link_type' => 'Guest post'];
        $this->postJson($this->url("links/$id/links"), [...$link, 'link_url' => 'https://othergarden.example/post'])->assertUnprocessable()->assertJsonValidationErrors('link_url');
        $this->postJson($this->url("links/$id/links"), [...$link, 'link_url' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->postJson($this->url("links/$id/links"), $link)->assertCreated();
        $this->postJson($this->url("links/$id/links"), $link)->assertUnprocessable()->assertJsonValidationErrors('link_url');
        $this->postJson($this->url("links/$id/links"), [...$link, 'client_id' => $this->foreign->id])->assertNotFound();

        // The website of a recorded link stays, and so does its client.
        $this->putJson($this->url("links/$id"), ['website' => 'other.example'])->assertUnprocessable();
        $this->putJson($this->url("links/$id"), ['website' => 'garden.example', 'authority' => 50])->assertOk();
        $this->as('admin')->deleteJson($this->url("links/$id"))->assertUnprocessable();
        $this->deleteJson($this->url("clients/{$this->account->id}"))->assertUnprocessable();
        $record = LinkRecord::query()->sole();
        $this->deleteJson($this->url("links/$id/links/$record->id"))->assertOk();
        $this->deleteJson($this->url("links/$id"))->assertOk();
        $this->assertDatabaseHas('activity_log', ['action' => 'link.recorded']);
        $this->assertDatabaseHas('activity_log', ['action' => 'link_prospect.deleted']);
    }

    public function test_each_role_sees_and_does_only_its_part(): void
    {
        $id = $this->prospect();
        $hidden = Client::query()->create(['workspace_id' => $this->space->id, 'name' => 'Not theirs', 'slug' => 'not-theirs', 'status' => 'active']);
        $link = ['link_url' => 'https://garden.example/hidden', 'link_type' => 'Directory'];
        $this->assertContains($this->as('team_leader')->postJson($this->url("links/$id/links"), [...$link, 'client_id' => $hidden->id])->status(), [403, 404]);
        $this->assertSame(0, LinkRecord::query()->count());
        $this->as('admin')->postJson($this->url("links/$id/links"), [...$link, 'client_id' => $hidden->id])->assertCreated();
        $this->getJson($this->url('links'))->assertJsonCount(1, 'data.0.links')->assertJsonPath('data.0.contact_email', 'editor@garden.example');

        // Links of a client someone cannot open do not show, not even as a yes.
        $this->as('team_leader')->getJson($this->url('links'))->assertJsonCount(0, 'data.0.links');
        $this->assertSame([], $this->found('?has_given_link=1'));
        $this->deleteJson($this->url("links/$id"))->assertForbidden();
        foreach (['writer', 'va'] as $role) {
            $this->as($role)->getJson($this->url('links'))->assertOk()->assertJsonPath('data.0.website', 'garden.example')->assertJsonMissingPath('data.0.contact_email')->assertJsonMissingPath('data.0.notes');
            $this->postJson($this->url('links'), ['website' => 'new.example'])->assertForbidden();
            $this->putJson($this->url("links/$id"), ['website' => 'garden.example'])->assertForbidden();
        }
        foreach (['sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('links'))->assertForbidden();
        }
        $this->as('admin')->getJson('/elsewhere/api/links')->assertForbidden();
    }

    public function test_the_tools_search_and_record_under_the_same_rules(): void
    {
        $id = $this->prospect();
        $token = $this->token('team_leader', [McpScope::LinksRead, McpScope::LinksWrite]);
        $row = $this->answer($token, 'search_link_prospects', ['industry' => 'garden', 'domain_authority_min' => 40, 'has_given_link' => false])['prospects'][0];
        $this->assertSame([$id, 'garden.example', []], [$row['id'], $row['website'], $row['links']]);
        $this->assertArrayNotHasKey('contact_email', $row);
        $link = ['prospect_id' => $id, 'client_id' => $this->account->id, 'link_url' => 'https://garden.example/a', 'link_type' => 'Guest post', 'notes' => 'From Claude'];
        $this->assertSame('From Claude', $this->answer($token, 'add_link_record', $link)['link']['notes']);
        $this->assertDatabaseHas('activity_log', ['action' => 'link.recorded', 'source' => 'mcp']);
        $this->assertRefused($token, 'add_link_record', $link);
        $this->assertRefused($token, 'add_link_record', [...$link, 'client_id' => $this->foreign->id, 'link_url' => 'https://garden.example/b']);
        $this->assertCount(1, $this->answer($token, 'search_link_prospects', ['has_given_link' => true])['prospects']);
        $this->assertRefused($this->token('team_leader', [McpScope::LinksRead]), 'add_link_record', [...$link, 'link_url' => 'https://garden.example/c']);
        $this->assertRefused($this->token('writer', [McpScope::ClientsRead]), 'search_link_prospects');
    }
}
