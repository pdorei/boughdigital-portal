<?php

namespace App\Services\Workspaces;

use App\Models\Client;
use App\Models\ClientCompetitor;
use App\Models\ClientDocument;
use App\Models\Workspace;
use App\Services\Storage\StorageSettingsService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Physical layout: workspaces/{workspace-id}/... keyed by immutable IDs so a
 * slug rename never moves files. Logos live on a publicly readable disk;
 * client documents live on a private disk and are only served through an
 * authorized download endpoint.
 *
 * Platform files that belong to no workspace (Upwork work samples) live under
 * platform/..., also on the private disk.
 */
class WorkspaceStorageService
{
    public function __construct(private StorageSettingsService $storageSettings) {}

    public function root(Workspace|int $workspace): string
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return "workspaces/{$id}";
    }

    public function logoDirectory(Workspace $workspace): string
    {
        return $this->root($workspace).'/logo';
    }

    public function clientDocumentsDirectory(Client $client): string
    {
        return $this->root($client->workspace_id)."/clients/{$client->id}/documents";
    }

    public function clientCompetitorsDirectory(Client $client): string
    {
        return $this->root($client->workspace_id)."/clients/{$client->id}/competitors";
    }

    public function upworkSamplesDirectory(): string
    {
        return 'platform/upwork/samples';
    }

    public function publicDisk(): string
    {
        return $this->storageSettings->activeDisk() === 's3' ? 's3' : 'public';
    }

    public function privateDisk(): string
    {
        return $this->storageSettings->activeDisk();
    }

    /**
     * @return array{disk: string, path: string}
     */
    public function storeLogo(Workspace $workspace, UploadedFile $file): array
    {
        // A unique name per upload means a replacement never overwrites the
        // logo that is still referenced by the database.
        $name = 'logo-'.Str::lower(Str::random(12)).'.'.$this->extensionFor($file);

        return $this->store($this->publicDisk(), $this->logoDirectory($workspace), $file, $name);
    }

    /**
     * @return array{disk: string, path: string}
     */
    public function storeClientDocument(Client $client, UploadedFile $file): array
    {
        $name = Str::uuid().'.'.$this->extensionFor($file);

        return $this->store($this->privateDisk(), $this->clientDocumentsDirectory($client), $file, $name);
    }

    /** @return array{disk: string, path: string} */
    public function storeMessageFile(int $workspaceId, UploadedFile $file): array
    {
        return $this->store($this->privateDisk(), $this->root($workspaceId).'/messages', $file, Str::uuid().'.'.$this->extensionFor($file));
    }

    /** @return array{disk: string, path: string} */
    public function storePolicy(int $workspaceId, UploadedFile $file): array
    {
        return $this->store($this->privateDisk(), $this->root($workspaceId).'/policies', $file, Str::uuid().'.'.$this->extensionFor($file));
    }

    /**
     * Copies a private file into the client's documents, also between disks.
     *
     * @return array{disk: string, path: string}
     */
    public function copyToClient(Client $client, string $disk, string $path): array
    {
        $target = $this->clientDocumentsDirectory($client).'/'.Str::uuid().'.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        $stream = $this->disk($disk)->readStream($path);
        if (! $stream || ! $this->disk($this->privateDisk())->writeStream($target, $stream)) {
            throw new RuntimeException('The file could not be copied.');
        }

        return ['disk' => $this->privateDisk(), 'path' => $target];
    }

    /**
     * Competitor logos are client business data, so they stay on the private
     * disk and are served through an authorized endpoint.
     *
     * @return array{disk: string, path: string}
     */
    public function storeCompetitorLogo(ClientCompetitor $competitor, UploadedFile $file): array
    {
        $name = "logo-{$competitor->id}-".Str::lower(Str::random(12)).'.'.$this->extensionFor($file);

        return $this->store($this->privateDisk(), $this->clientCompetitorsDirectory($competitor->client), $file, $name);
    }

    /**
     * @return array{disk: string, path: string}
     */
    public function storeUpworkSample(UploadedFile $file): array
    {
        $name = Str::uuid()->toString().'.'.$this->extensionFor($file);

        return $this->store($this->privateDisk(), $this->upworkSamplesDirectory(), $file, $name);
    }

    public function logoUrl(Workspace $workspace): ?string
    {
        if (blank($workspace->logo_path)) {
            return null;
        }

        $name = $workspace->logo_disk ?: 'public';
        $disk = $this->disk($name);

        // A private bucket has no lasting address. A public one is used only when it was configured.
        return $name === 's3' && blank(config('filesystems.disks.s3.url'))
            ? $disk->temporaryUrl($workspace->logo_path, now()->addDay()->startOfHour())
            : $disk->url($workspace->logo_path);
    }

    public function download(ClientDocument $document): Response
    {
        return $this->downloadFile($document->storage_disk, $document->storage_path, $document->original_name ?: basename($document->storage_path), 'The file for this document is missing.');
    }

    /**
     * Streams a private file as a download, or redirects to a short-lived
     * signed URL on S3. Callers authorize first.
     */
    public function downloadFile(string $diskName, string $path, string $filename, string $missing = 'The file is missing.'): Response
    {
        $disk = $this->disk($diskName);

        abort_unless($disk->exists($path), 404, $missing);

        if ($diskName === 's3') {
            return redirect()->away($disk->temporaryUrl($path, now()->addMinutes(5), [
                'ResponseContentDisposition' => $this->attachment($filename),
            ]));
        }

        return $disk->download($path, $filename, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** The name with a plain fallback, so accents survive the header and quotes cannot break it. */
    private function attachment(string $filename): string
    {
        $filename = str_replace(['/', '\\'], '-', $filename);

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, str_replace('%', '', Str::ascii($filename)) ?: 'file');
    }

    /**
     * Displays a private image in the browser (for example an <img> source).
     */
    public function inline(string $disk, string $path): Response
    {
        $filesystem = $this->disk($disk);

        abort_unless($filesystem->exists($path), 404);

        if ($disk === 's3') {
            return redirect()->away($filesystem->temporaryUrl($path, now()->addMinutes(5)));
        }

        return $filesystem->response($path, null, [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function delete(?string $disk, ?string $path): void
    {
        if (blank($disk) || blank($path)) {
            return;
        }

        if (! $this->disk($disk)->delete($path)) {
            Log::warning('Could not delete stored file.', ['disk' => $disk, 'path' => $path]);
        }
    }

    public function deleteWorkspaceFiles(Workspace $workspace): void
    {
        foreach (array_unique([$this->publicDisk(), $this->privateDisk(), 'public', 'local']) as $disk) {
            if (! $this->disk($disk)->deleteDirectory($this->root($workspace))) {
                Log::warning('Could not delete workspace storage directory.', ['disk' => $disk, 'workspace_id' => $workspace->id]);
            }
        }
    }

    public function disk(string $name): Filesystem
    {
        $this->storageSettings->configureDisk($name);

        return Storage::disk($name);
    }

    /**
     * @return array{disk: string, path: string}
     */
    private function store(string $disk, string $directory, UploadedFile $file, string $name): array
    {
        $path = $this->disk($disk)->putFileAs($directory, $file, $name);

        if ($path === false || ! $this->disk($disk)->exists($path)) {
            throw new RuntimeException('The file could not be stored.');
        }

        return ['disk' => $disk, 'path' => $path];
    }

    /**
     * Derived from the detected MIME type, never from the client-supplied name.
     */
    private function extensionFor(UploadedFile $file): string
    {
        return strtolower($file->guessExtension() ?: 'bin');
    }
}
