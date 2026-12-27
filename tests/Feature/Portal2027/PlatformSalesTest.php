<?php

namespace Tests\Feature\Portal2027;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Sales opened from the platform menu: the page of a workspace, never a second set of rules. */
class PlatformSalesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_the_platform_sales_page_lists_active_workspaces_only(): void
    {
        $this->other->update(['settings' => ['timezone' => 'Pacific/Auckland']]);
        $this->workspace('closed')->update(['is_active' => false]);

        $payload = $this->payload($this->as('owner')->get('/admin/sales')->assertOk());

        $this->assertSame(['sales', 'admin'], [$payload['page'], $payload['section']]);
        $this->assertEqualsCanonicalizing(['bough', 'elsewhere'], array_column($payload['pageData']['sales_workspaces'], 'slug'));
        $this->assertTrue($payload['abilities']['*']);
        $zones = array_column($payload['pageData']['sales_workspaces'], 'date_preferences', 'slug');
        $this->assertSame('Pacific/Auckland', $zones['elsewhere']['timezone']['value']);
        $this->getJson('/closed/api/sales/leads')->assertNotFound();
    }

    public function test_only_a_super_admin_opens_the_platform_sales_page(): void
    {
        foreach (['admin', 'sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->get('/admin/sales')->assertForbidden();
        }
        auth()->logout();
        $this->get('/admin/sales')->assertRedirect('/login');
    }

    public function test_a_super_admin_works_in_the_sales_section_of_every_workspace_and_leads_stay_apart(): void
    {
        $this->as('owner');
        foreach (['bough' => 'elsewhere', 'elsewhere' => 'bough'] as $slug => $not) {
            foreach (['options', 'overview', 'leads', 'board', 'pipeline', 'schedule', 'templates', 'results', 'blocked', 'named-clients'] as $list) {
                $this->getJson("/$slug/api/sales/$list")->assertOk();
            }
            $id = $this->postJson("/$slug/api/sales/leads", ['company' => "Lead of $slug", 'website' => "https://$slug.example"])->assertCreated()->json('data.id');
            $this->patchJson("/$slug/api/sales/leads/$id", ['notes' => 'Called'])->assertOk();
            $this->getJson("/$not/api/sales/leads/$id")->assertNotFound();
            $this->patchJson("/$not/api/sales/leads/$id", ['notes' => 'Wrong place'])->assertNotFound();
        }
        $this->assertSame(['bough', 'elsewhere'], Lead::query()->with('workspace')->orderBy('id')->get()->pluck('workspace.slug')->all());
    }

    private function payload(TestResponse $response): array
    {
        return $response->viewData('boughPayload');
    }
}
