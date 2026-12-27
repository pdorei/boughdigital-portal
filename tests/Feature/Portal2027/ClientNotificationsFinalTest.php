<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\InboxMessage;
use App\Models\UserNotification;
use App\Services\Clients\ClientReleaseService;
use App\Services\Messaging\OutboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class ClientNotificationsFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    public function test_a_client_hears_about_a_shared_document_only_after_the_team_leader_agreed(): void
    {
        $document = $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'Year plan', 'document_type' => 'link', 'folder' => 'strategy', 'provider' => 'external_link', 'external_url' => 'https://example.test/plan']);
        $stranger = $this->member($this->space, UserRole::Client);
        $this->grantClientAccess($stranger, $this->client($this->space, 'birch'));
        $release = app(ClientReleaseService::class)->request($this->account, $this->people['admin'], 'document', $document->title, $document->id);
        $this->assertSame([], $this->events('client'));

        $this->as('client')->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertForbidden();
        $this->as('team_leader')->postJson($this->url("releases/$release->id/decision"), ['approve' => true])->assertOk();
        $this->assertSame(['document.shared'], $this->events('client'));
        $this->as('client')->getJson($this->url('notifications'))->assertOk()->assertSee('Year plan');
        $this->actingAs($stranger)->getJson($this->url('notifications'))->assertOk()->assertDontSee('Year plan');
    }

    public function test_a_client_hears_that_a_request_was_answered_only_when_the_answer_was_sent(): void
    {
        $this->as('client')->postJson($this->url('portal/requests'), ['body' => 'Two more articles please'])->assertCreated();
        $outbox = app(OutboxService::class);
        $reply = $outbox->draft($this->account, $this->people['team_leader'], ['to' => 'kim@acorn.example', 'subject' => 'Re', 'body' => 'SECRET-DRAFT', 'source' => 'reply', 'inbox_message_id' => InboxMessage::query()->sole()->id]);
        $this->assertNotContains('request.answered', $this->events('client'));

        $this->as('team_leader')->postJson($this->url("outbox/$reply->id/approve"), ['send' => true, 'content_hash' => $outbox->hash($reply->refresh())])->assertOk();
        $this->assertContains('request.answered', $this->events('client'));
        $this->as('client')->getJson($this->url('notifications'))->assertOk()->assertSee('Your request was answered.')->assertDontSee('SECRET-DRAFT');
    }

    private function events(string $role): array
    {
        return UserNotification::query()->where('user_id', $this->people[$role]->id)->orderBy('id')->pluck('event')->all();
    }
}
