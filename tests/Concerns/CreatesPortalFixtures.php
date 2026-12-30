<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Article;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Services\Sales\LeadService;
use Illuminate\Support\Facades\DB;

/** One workspace with a person in every role and a client owned by the team leader, plus a second workspace to leak into. */
trait CreatesPortalFixtures
{
    use CreatesWorkspaceFixtures;

    protected Workspace $space;

    protected Workspace $other;

    protected Client $account;

    protected Client $foreign;

    /** @var array<string, User> */
    protected array $people = [];

    protected function setUpPortal(): void
    {
        $this->space = $this->workspace();
        $this->other = $this->workspace('elsewhere');
        foreach (UserRole::workspaceRoles() as $role) {
            $this->people[$role->value] = $this->member($this->space, $role, ['name' => 'QA '.$role->label()]);
        }
        $this->people['owner'] = User::factory()->create(['role' => 'super_admin', 'workspace_id' => null]);
        $this->account = $this->client($this->space, 'acorn-legal', ['team_leader_id' => $this->people['team_leader']->id, 'lead_writer_id' => $this->people['writer']->id, 'monthly_word_allowance' => 5000]);
        $this->account->contacts()->create(['name' => 'Kim', 'email' => 'kim@acorn.example']);
        $this->foreign = $this->client($this->other, 'foreign-client');
        foreach (['team_leader', 'writer', 'va', 'client'] as $role) {
            $this->grantClientAccess($this->people[$role], $this->account);
        }
        WriterProfile::query()->create(['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'word_rate' => 0.10]);
    }

    protected function as(string $role): static
    {
        return $this->actingAs($this->people[$role]);
    }

    protected function url(string $path): string
    {
        return "/bough/api/$path";
    }

    protected function permit(string $role, string $permission): void
    {
        DB::table('role_permissions')->insertOrIgnore(['role' => $role, 'permission' => $permission, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function piece(array $attributes = []): Article
    {
        // Known to the client, like every piece from before a release was needed.
        $piece = Article::query()->make([
            'workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'How to choose a lawyer', 'status' => 'draft', 'stage' => 'writing', 'content_type' => 'article',
            'word_target' => 10, 'assigned_writer_id' => $this->people['writer']->id, 'writer_rate' => 0.10, 'writer_rate_type' => 'per_word', 'content_body' => '<p>one two three four five</p>', 'word_count' => 5, ...$attributes,
        ])->forceFill(['visible_to_client' => true]);
        $piece->save();

        return $piece->refresh();
    }

    /** For tests of the hours, the limit or the follow-ups. The review itself is in OutreachReviewTest. */
    protected function withoutReview(?Workspace $workspace = null): void
    {
        $workspace ??= $this->space;
        $settings = $workspace->refresh()->settings ?? [];
        $workspace->update(['settings' => [...$settings, 'sales' => [...$settings['sales'] ?? [], 'review' => false]]]);
    }

    protected function lead(array $attributes = []): Lead
    {
        $data = ['company' => 'Harbour Plumbing', 'website' => 'https://harbour.example', 'email' => 'hello@harbour.example', ...$attributes];
        $data += $data['email'] ? ['email_source' => 'referral', 'email_source_at' => now()] : [];

        return Lead::query()->create(['workspace_id' => $this->space->id, 'identity' => LeadService::identity($data['company'], $data['website']), 'status' => 'queued', ...$data])->refresh();
    }
}
