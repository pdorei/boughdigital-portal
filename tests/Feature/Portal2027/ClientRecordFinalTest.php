<?php

namespace Tests\Feature\Portal2027;

use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\UserNotification;
use App\Services\Clients\ClientAiConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Business details, internal background, folders and files the client sends. */
class ClientRecordFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Storage::fake('local');
    }

    private function pdf(string $name = 'Brand guide.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    public function test_business_details_are_kept_and_only_shown_to_the_people_who_run_the_account(): void
    {
        $url = $this->url("clients/{$this->account->id}");
        $data = ['registration_number' => '51 824 753 556', 'phone' => '02 5550 0000', 'address' => '1 Test Street, Sydney', 'mailing_address' => 'PO Box 9'];
        $this->as('admin')->patchJson($url, $data)->assertOk()->assertJson(['data' => $data]);
        $this->as('team_leader')->getJson($url)->assertOk()->assertJsonPath('data.phone', '02 5550 0000');
        $this->as('writer')->getJson($url)->assertOk()->assertDontSee('51 824');
        $this->patchJson($url, ['phone' => '1'])->assertForbidden();
    }

    public function test_the_background_is_internal(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile/background");
        $this->as('team_leader')->putJson($url, ['challenges' => 'Few leads', 'priorities' => 'SECRET-PRIORITY'])->assertOk()->assertJsonPath('data.background.0.text', 'Few leads');
        // A field that is not sent stays as it is; an empty one is removed.
        $this->as('admin')->putJson($url, ['challenges' => null, 'team' => 'Two people'])->assertOk()->assertJsonPath('data.background.0.text', null)->assertJsonPath('data.background.1.text', 'SECRET-PRIORITY');
        $this->as('writer')->putJson($url, ['challenges' => 'x'])->assertForbidden();
        $this->getJson($this->url("clients/{$this->account->id}/profile"))->assertOk()->assertJsonPath('data.background', null)->assertJsonPath('data.questionnaire', null)->assertDontSee('SECRET-PRIORITY');
        $this->as('va')->getJson($this->url("clients/{$this->account->id}"))->assertDontSee('SECRET-PRIORITY');
        foreach (['overview', 'reports', 'content', 'plan'] as $page) {
            $this->as('client')->getJson($this->url("portal/$page"))->assertOk()->assertDontSee('SECRET-PRIORITY');
        }
        $this->as('client')->putJson($url, ['challenges' => 'x'])->assertStatus(403);
        $this->as('admin')->putJson($this->url("clients/{$this->foreign->id}/profile/background"), ['challenges' => 'x'])->assertNotFound();
    }

    public function test_a_client_sends_files_only_when_allowed(): void
    {
        $send = fn (string $role, ?UploadedFile $file = null, array $more = []) => $this->as($role)->post($this->url('portal/documents'), ['file' => $file ?? $this->pdf(), ...$more], ['Accept' => 'application/json']);
        $send('client')->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->getJson($this->url('portal/reports'))->assertOk()->assertJsonPath('can.upload', false);
        $this->account->update(['allow_uploads' => true]);
        $this->getJson($this->url('portal/reports'))->assertOk()->assertJsonPath('can.upload', true);

        $id = $send('client', more: ['title' => 'Our brand'])->assertCreated()->assertJsonPath('data.0.title', 'Our brand')->assertJsonPath('data.0.yours', true)->json('data.0.id');
        $document = ClientDocument::query()->findOrFail($id);
        $this->assertSame([true, false, 'other', $this->account->id], [$document->from_client, $document->visible_to_client, $document->folder->value, $document->client_id]);
        $this->assertStringStartsWith("workspaces/{$this->space->id}/clients/{$this->account->id}/documents/", $document->storage_path);
        Storage::disk('local')->assertExists($document->storage_path);
        $this->assertSame(1, UserNotification::query()->where(['user_id' => $this->people['team_leader']->id, 'event' => 'document.received'])->count());
        $this->as('client')->get($this->url("portal/reports/$id"))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload('Brand guide.pdf');
        $this->as('team_leader')->getJson($this->url('documents'))->assertOk()->assertJsonPath('data.0.from_client', true);
        // Our own title for it is not shown to them before it is released.
        $this->putJson($this->url("documents/$id"), ['title' => 'SECRET-TITLE'])->assertOk();
        $this->as('client')->getJson($this->url('portal/reports'))->assertOk()->assertDontSee('SECRET-TITLE')->assertJsonPath('data.0.title', 'Our brand');

        // The content counts, not the name. A fake file would report the type of its name, so this is a real one.
        file_put_contents($path = tempnam(sys_get_temp_dir(), 'up'), '<html><script>alert(1)</script></html>');
        $send('client', new UploadedFile($path, 'photo.png', 'image/png', null, true))->assertUnprocessable();
        $send('client', UploadedFile::fake()->createWithContent('page.html', '<html></html>'))->assertUnprocessable();
        $send('client', UploadedFile::fake()->create('big.pdf', 20 * 1024 + 1, 'application/pdf'))->assertUnprocessable();
        foreach (['admin', 'team_leader', 'writer', 'va', 'sales'] as $role) {
            $send($role)->assertForbidden();
        }
        $this->assertSame(1, ClientDocument::query()->count());
    }

    public function test_the_questionnaire_is_answered_by_staff_or_the_client_and_becomes_a_document(): void
    {
        $profile = $this->url("clients/{$this->account->id}/profile");
        $answer = fn (array $sections, string $key) => collect($sections)->pluck('questions')->flatten(1)->firstWhere('key', $key)['answer'];
        $this->as('team_leader')->putJson("$profile/background", ['priorities' => 'SECRET-PRIORITY'])->assertOk();
        $this->postJson("$profile/questionnaire/document")->assertUnprocessable()->assertJsonValidationErrors('questionnaire');
        $shown = $this->putJson("$profile/questionnaire", ['company' => 'A family firm from 1990', 'tones' => ['Friendly', 'Frank']])->assertOk()->json('data.questionnaire');
        $this->assertSame(['A family firm from 1990', ['Friendly', 'Frank'], null], [$answer($shown, 'company'), $answer($shown, 'tones'), $answer($shown, 'usp')]);
        $this->putJson("$profile/questionnaire", ['tones' => ['Made up']])->assertUnprocessable();
        $this->as('writer')->putJson("$profile/questionnaire", ['company' => 'x'])->assertForbidden();
        $this->as('admin')->putJson($this->url("clients/{$this->foreign->id}/profile/questionnaire"), ['company' => 'x'])->assertNotFound();

        // The client answers too, once the switch is on, and never sees the internal notes.
        $portal = $this->url('portal/questionnaire');
        $this->as('client')->getJson($portal)->assertForbidden();
        $this->putJson($portal, ['usp' => 'x'])->assertForbidden();
        $this->account->update(['allow_uploads' => true]);
        $this->getJson($portal)->assertOk()->assertDontSee('SECRET-PRIORITY')->assertDontSee('A family firm from 1990');
        $shown = $this->putJson($portal, ['usp' => 'We answer within a day', 'priorities' => 'Overwritten'])->assertOk()->json('data');
        $this->assertSame([null, 'We answer within a day'], [$answer($shown, 'company'), $answer($shown, 'usp')]);
        // A correction by our team stays with our team; the client keeps reading their own words.
        $this->as('admin')->putJson("$profile/questionnaire", ['usp' => 'We answer within a day, they say'])->assertOk();
        $this->assertSame('We answer within a day', $answer($this->as('client')->getJson($portal)->assertOk()->json('data'), 'usp'));
        $this->assertSame('A family firm from 1990', $this->account->refresh()->background['company']);
        $this->as('admin')->putJson("$profile/background", ['team' => 'Two people'])->assertOk();
        $this->assertSame('We answer within a day', $answer($this->as('client')->getJson($portal)->json('data'), 'usp'));
        $this->assertSame('SECRET-PRIORITY', $this->account->refresh()->background['priorities']);
        $this->assertSame(1, UserNotification::query()->where(['user_id' => $this->people['team_leader']->id, 'event' => 'client.questionnaire'])->count());
        foreach (['team_leader', 'writer', 'sales'] as $role) {
            $this->as($role)->putJson($portal, ['usp' => 'x'])->assertForbidden();
        }

        $context = app(ClientAiConfigService::class)->asText($this->account);
        $this->assertStringContainsString('We answer within a day', $context);
        $this->assertStringContainsString('Friendly, Frank', $context);
        $this->assertStringNotContainsString('SECRET-PRIORITY', $context);

        $id = $this->as('team_leader')->postJson("$profile/questionnaire/document")->assertCreated()->json('data.id');
        $document = ClientDocument::query()->findOrFail($id);
        $this->assertSame(['immersion', 'Content immersion document', false], [$document->folder->value, DocumentType::query()->findOrFail($document->document_type_id)->name, $document->visible_to_client]);
        $text = $this->word(Storage::disk('local')->path($document->storage_path));
        foreach (['We answer within a day', 'Which country is your website aimed at?', 'Not answered yet.'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('SECRET-PRIORITY', $text);
        $row = collect($this->getJson("$profile/checklist")->assertOk()->json('data'))->firstWhere('from_answers', true);
        $this->assertCount(1, $row['documents']);
        $this->postJson("$profile/checklist/{$row['id']}/draft")->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->as('writer')->postJson("$profile/questionnaire/document")->assertForbidden();
    }

    private function word(string $path): string
    {
        $zip = new \ZipArchive;
        $zip->open($path);

        return html_entity_decode(strip_tags($zip->getFromName('word/document.xml')), ENT_QUOTES | ENT_XML1);
    }

    public function test_files_of_one_client_stay_with_that_client(): void
    {
        $birch = $this->client($this->space, 'birch', ['allow_uploads' => true]);
        // Somebody else's client in the address is not found.
        $this->as('client')->post($this->url("portal/documents?client_id=$birch->id"), ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertNotFound();
        $other = $birch->documents()->create(['workspace_id' => $this->space->id, 'title' => 'BIRCH-FILE', 'provider' => 'upload', 'folder' => 'other', 'document_type' => 'x', 'storage_disk' => 'local', 'storage_path' => 'x', 'from_client' => true]);
        $this->account->documents()->create(['workspace_id' => $this->space->id, 'title' => 'INTERNAL-FILE', 'provider' => 'upload', 'folder' => 'other', 'document_type' => 'x', 'storage_disk' => 'local', 'storage_path' => 'y']);
        $this->getJson($this->url('portal/reports'))->assertOk()->assertDontSee('BIRCH-FILE')->assertDontSee('INTERNAL-FILE');
        $this->getJson($this->url("portal/reports/$other->id"))->assertNotFound();
    }

    public function test_a_client_has_its_own_set_of_folders(): void
    {
        $client = $this->url("clients/{$this->account->id}");
        $this->as('admin')->getJson($client)->assertOk()->assertJsonCount(8, 'data.folders');
        $this->patchJson($client, ['folders' => ['made_up']])->assertUnprocessable();
        $this->patchJson($client, ['folders' => ['brand_assets']])->assertOk()->assertJsonPath('data.folders', ['brand_assets', 'content', 'reports', 'other']);
        $link = fn (string $folder) => $this->postJson($this->url('documents'), ['kind' => 'link', 'client_id' => $this->account->id, 'title' => 'Logo', 'external_url' => 'https://example.com/logo', 'folder' => $folder]);
        $link('seo')->assertUnprocessable()->assertJsonValidationErrors('folder');
        $id = $link('brand_assets')->assertSuccessful()->json('data.id');
        $this->patchJson($this->url("documents/$id"), ['folder' => 'technical'])->assertUnprocessable();
        $this->patchJson($client, ['folders' => null])->assertOk()->assertJsonCount(8, 'data.folders');
        // A document stays where it was when its folder is no longer offered.
        $this->patchJson($client, ['folders' => ['seo']])->assertOk();
        $this->patchJson($this->url("documents/$id"), ['title' => 'New logo'])->assertOk()->assertJsonPath('data.folder', 'brand_assets');
    }

    public function test_access_details_have_a_place_for_the_account_number(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile/access");
        $this->as('admin')->postJson($url, ['service' => 'Google Ads', 'status' => 'granted', 'account_id' => '123-456-7890', 'secret' => 'DEVELOPER-TOKEN'])->assertOk()->assertJsonPath('data.access.0.account_id', '123-456-7890')->assertDontSee('DEVELOPER-TOKEN');
        $this->assertContains('HubSpot CRM', $this->getJson($this->url('client-options'))->assertOk()->json('data.access_services'));
        $this->as('writer')->postJson($url, ['service' => 'Google Ads', 'status' => 'granted'])->assertForbidden();
    }
}
