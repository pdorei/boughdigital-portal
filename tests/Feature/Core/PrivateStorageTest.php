<?php

namespace Tests\Feature\Core;

use App\Models\ClientDocument;
use App\Services\Storage\StorageSettingsService;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Private files on both kinds of disk. S3 itself is replaced here; addresses are signed without a network. */
class PrivateStorageTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function upload(string $name, string $content): ?int
    {
        // A real file: Laravel's fake ones report the type their name suggests.
        file_put_contents($path = tempnam(sys_get_temp_dir(), 'upload'), $content);
        $response = $this->as('admin')->postJson($this->url('documents'), ['kind' => 'upload', 'client_id' => $this->account->id, 'folder' => 'other', 'file' => new UploadedFile($path, $name, test: true)]);

        return $response->status() === 201 ? $response->json('data.id') : null;
    }

    private function useS3(): void
    {
        app(StorageSettingsService::class)->update(['driver' => 's3', 's3' => ['access_key_id' => 'QAKEY', 'secret_access_key' => 'qa-secret', 'region' => 'ap-southeast-2', 'bucket' => 'qa-private']]);
    }

    public function test_content_and_name_must_both_be_an_allowed_type(): void
    {
        Storage::fake('local');
        $pdf = "%PDF-1.4\n%%EOF";
        $this->assertNotNull($this->upload('plan.pdf', $pdf));
        $this->assertNull($this->upload('plan.exe', $pdf), 'A harmless file may not be downloaded under a dangerous name.');
        $this->assertNull($this->upload('page.html', '<html><script>alert(1)</script></html>'));
        $this->assertNull($this->upload('page.pdf', '<html><script>alert(1)</script></html>'));
        $this->assertNull($this->upload('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        $this->assertNull($this->upload('run.php', '<?php echo 1;'));
        $this->assertSame(1, ClientDocument::query()->withoutGlobalScopes()->where('client_id', $this->account->id)->count());
    }

    public function test_a_local_download_cannot_be_shown_as_a_page_or_kept_by_a_proxy(): void
    {
        Storage::fake('local');
        $id = $this->upload('Übersicht "Q4".pdf', "%PDF-1.4\n%%EOF");
        $response = $this->as('admin')->get($this->url("documents/$id/download"))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Route::has('storage.local'), 'The framework must not offer a second way to private files.');
    }

    public function test_s3_downloads_use_a_short_lived_signed_address_with_a_safe_name(): void
    {
        $this->useS3();
        $disk = Mockery::mock(Storage::build(['driver' => 's3', 'key' => 'QAKEY', 'secret' => 'qa-secret', 'region' => 'ap-southeast-2', 'bucket' => 'qa-private']))->makePartial();
        $disk->shouldReceive('exists')->andReturnTrue();
        app(StorageSettingsService::class)->configureDisk('s3');
        Storage::set('s3', $disk);
        $url = app(WorkspaceStorageService::class)->downloadFile('s3', 'workspaces/1/clients/2/documents/x.pdf', "Übersicht \"Q4\"\r\n/x.pdf")->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('300', $query['X-Amz-Expires']);
        $this->assertNotEmpty($query['X-Amz-Signature']);
        $this->assertStringNotContainsString("\n", $query['response-content-disposition']);
        $this->assertStringStartsWith('attachment; filename="Ubersicht', $query['response-content-disposition']);
        $this->assertStringContainsString("filename*=utf-8''%C3%9Cbersicht", $query['response-content-disposition']);
    }

    public function test_a_logo_in_a_private_bucket_gets_a_signed_address(): void
    {
        $this->useS3();
        $this->space->forceFill(['logo_disk' => 's3', 'logo_path' => 'workspaces/1/logo/logo-a.png'])->save();
        $this->assertStringContainsString('X-Amz-Signature=', $this->space->refresh()->logo_url);
        app(StorageSettingsService::class)->update(['s3' => ['url' => 'https://cdn.example']]);
        $this->assertSame('https://cdn.example/workspaces/1/logo/logo-a.png', $this->space->refresh()->logo_url);
    }
}
