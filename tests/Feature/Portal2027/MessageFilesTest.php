<?php

namespace Tests\Feature\Portal2027;

use App\Enums\DocumentSource;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\MessageFile;
use App\Models\OutboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class MessageFilesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpPortal();
        $this->withoutReview();
        // Inside the sending hours, whenever the tests run.
        $this->travelTo(today('Australia/Sydney')->setTime(10, 0));
    }

    private function text(string $name = 'notes.txt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, 'A plain note.');
    }

    public function test_an_incoming_message_keeps_its_files_and_only_its_readers_can_open_them(): void
    {
        $id = $this->as('admin')->post($this->url('inbox'), ['channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'Please see the file.', 'files' => [$this->text('brief é.txt')]], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $file = $this->as('team_leader')->getJson($this->url("inbox/$id"))->assertOk()->assertJsonMissingPath('data.files.0.storage_path')->json('data.files.0');
        $this->assertSame('brief é.txt', $file['name']);
        $this->as('team_leader')->get($file['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->getJson($file['url'])->status(), [403, 404], $role);
        }
        $this->as('admin')->getJson(str_replace('/bough/', '/elsewhere/', $file['url']))->assertForbidden();
        $this->assertStringStartsWith("workspaces/{$this->space->id}/messages/", MessageFile::query()->sole()->storage_path);
    }

    public function test_a_file_the_library_refuses_is_refused_here_and_nothing_is_kept(): void
    {
        $page = UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>');
        $this->as('admin')->post($this->url('inbox'), ['channel' => 'email', 'from_name' => 'Kim', 'body' => 'x', 'files' => [$page]], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(0, InboxMessage::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_file_added_to_a_client_reply_is_part_of_what_the_team_leader_approves(): void
    {
        $message = InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'Can you send the plan?', 'assigned_to' => $this->people['team_leader']->id, 'status' => 'open', 'received_at' => now()]);
        $this->as('team_leader')->post($this->url("inbox/$message->id/reply"), ['body' => 'Here it is.', 'files' => [$this->text('plan.txt')]], ['Accept' => 'application/json'])->assertOk();
        $email = OutboxMessage::query()->sole();
        $document = ClientDocument::query()->whereBelongsTo($this->account)->sole();
        $this->assertSame([$document->id], $email->document_ids);

        $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk()->assertJsonPath('data.attachments.0.name', 'plan.txt');
        // Another file is a change to the email, so the approval no longer holds.
        $this->as('team_leader')->post($this->url("outbox/$email->id"), ['_method' => 'PATCH', 'files' => [$this->text('second.txt')]], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonCount(2, 'data.attachments');
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
    }

    public function test_a_refused_email_leaves_no_document_behind(): void
    {
        $link = ClientDocument::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'Shared doc', 'document_type' => 'General', 'folder' => 'other', 'provider' => DocumentSource::GoogleDoc, 'external_url' => 'https://docs.google.com/document/d/1']);
        $this->as('team_leader')->post($this->url('outbox'), ['client_id' => $this->account->id, 'to' => 'kim@acorn.example', 'subject' => 'Plan', 'body' => 'Hi', 'document_ids' => [$link->id], 'files' => [$this->text()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('document_ids');
        $this->assertSame(1, ClientDocument::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_conversation_and_files_of_a_lead_follow_it_when_it_becomes_a_client(): void
    {
        $lead = $this->lead(['status' => 'won']);
        $this->as('sales')->post($this->url("sales/leads/$lead->id/reply"), ['body' => 'Our terms are attached.', 'sent_elsewhere' => 1, 'files' => [$this->text('terms.txt')]], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.messages.0.files.0.name', 'terms.txt');
        $waiting = InboxMessage::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'channel' => 'email', 'from_name' => 'Lee', 'from_address' => 'hello@harbour.example', 'body' => 'We accept.', 'assigned_to' => $this->people['sales']->id, 'status' => 'open', 'received_at' => now()]);
        $file = MessageFile::query()->sole();

        $id = $this->as('sales')->postJson($this->url("sales/leads/$lead->id/convert"))->assertOk()->json('data.client.id');
        $client = Client::query()->findOrFail($id);
        $document = $client->documents()->sole();
        $this->assertSame('terms.txt', $document->original_name);
        $this->assertNotSame($file->storage_path, $document->storage_path);
        $this->assertSame('A plain note.', Storage::disk('local')->get($document->storage_path));
        // Open messages now follow the rules for clients.
        $this->assertSame([$client->id, null], [$waiting->refresh()->client_id, $waiting->lead_id]);

        $url = $this->url("message-files/$file->id");
        $this->as('team_leader')->getJson($this->url("clients/$id/profile/history"))->assertNoAccess();
        $this->as('team_leader')->getJson($url)->assertNotFound();
        $this->grantClientAccess($this->people['team_leader'], $client);
        $this->as('team_leader')->getJson($this->url("clients/$id/profile/history"))->assertOk()->assertJsonPath('data.0.body', 'Our terms are attached.')->assertJsonPath('data.0.files.0.name', 'terms.txt');
        $this->as('team_leader')->get($url)->assertOk();
        $this->grantClientAccess($this->people['writer'], $client);
        $this->as('writer')->getJson($this->url("clients/$id/profile/history"))->assertForbidden();
        // Converting again changes nothing.
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/convert"))->assertOk();
        $this->assertSame(1, $client->documents()->count());
    }

    public function test_deleting_a_lead_removes_its_stored_files(): void
    {
        $lead = $this->lead();
        $this->as('admin')->post($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi', 'sent_elsewhere' => 1, 'files' => [$this->text()]], ['Accept' => 'application/json'])->assertOk();
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->as('admin')->deleteJson($this->url("sales/leads/$lead->id"))->assertOk();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_other_domains_and_the_author_of_new_records_are_kept(): void
    {
        $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['other_domains' => ['https://Shop.Acorn.example/', 'shop.acorn.example', 'acorn.net']])->assertOk()->assertJsonPath('data.other_domains', ['shop.acorn.example', 'acorn.net']);
        $this->as('admin')->patchJson($this->url("clients/{$this->account->id}"), ['other_domains' => ['not a domain']])->assertUnprocessable();
        $this->as('admin')->postJson($this->url("clients/{$this->account->id}/profile/contacts"), ['name' => 'Jo'])->assertSuccessful();
        $contact = $this->account->contacts()->latest('id')->first();
        $this->assertSame([$this->people['admin']->id, $this->space->id], [$contact->created_by, $contact->workspace_id]);
    }
}
