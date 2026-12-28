<?php

namespace App\Services\Documents;

use App\Enums\ActivityEvent;
use App\Enums\DocumentFolder;
use App\Enums\DocumentSource;
use App\Enums\OutboxStatus;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Clients\TeamLeaderService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\DocumentBlocks;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DocumentService
{
    public function __construct(private ActivityLogger $activity, private WorkspaceStorageService $storage, private ClientReleaseService $releases, private TeamLeaderService $leaders, private PortalNotifier $notifier) {}

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $folder = DocumentFolder::tryFrom((string) ($filters['folder'] ?? ''));
        $source = DocumentSource::tryFrom((string) ($filters['source'] ?? ''));

        $query = ClientDocument::query()
            ->with(['workspace:id,slug', 'client:id,name,slug', 'creator:id,name'])
            ->whereBelongsTo($workspace)
            ->visibleTo($user, $workspace)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('title', "%{$search}%")
                ->orWhereLike('original_name', "%{$search}%")
                ->orWhereLike('document_type', "%{$search}%")))
            ->when($folder, fn ($query) => $query->where('folder', $folder))
            ->when($source, fn ($query) => $query->where('provider', $source))
            ->when($filters['client_id'] ?? null, fn ($query, $clientId) => $query->where('client_id', (int) $clientId))
            ->latest();

        return Pagination::paginate($query, $filters);
    }

    public function listForClient(Client $client, User $user): Collection
    {
        abort_unless($user->can('view', $client) && $user->hasPermission('operations.documents.view', $client->workspace_id), 403);

        return $client->documents()->with('workspace:id,slug')->orderBy('folder')->orderBy('title')->get();
    }

    public function findInWorkspace(Workspace $workspace, int $id): ClientDocument
    {
        return ClientDocument::query()->whereBelongsTo($workspace)->findOrFail($id);
    }

    public function upload(Client $client, User $user, UploadedFile $file, array $data, string $source = 'portal'): ClientDocument
    {
        abort_unless($user->can('create', [ClientDocument::class, $client]), 403);
        $document = $this->store($client, $user, $file, $data);
        $this->activity->log(ActivityEvent::DocumentUploaded, $client->workspace, $user, $document, [
            'title' => $document->title,
            'folder' => $document->folder->value,
            'size_bytes' => $document->size_bytes,
        ], $source);

        return $document;
    }

    /** A document the portal made itself, as a Word or PDF file. */
    public function make(Client $client, User $user, DocumentBlocks $blocks, string $title, string $format, DocumentFolder $folder, ?DocumentType $type = null, ?string $kind = null): ClientDocument
    {
        abort_unless($user->can('create', [ClientDocument::class, $client]), 403);
        $file = $blocks->file($title, $format);
        $path = tempnam(sys_get_temp_dir(), 'doc');
        try {
            File::put($path, $file['contents']);

            return DB::transaction(function () use ($client, $user, $path, $file, $title, $folder, $type, $kind) {
                $document = $this->upload($client, $user, new UploadedFile($path, $file['name'], $file['mime'], null, true), ['title' => mb_substr($title, 0, 255), 'folder' => $folder, 'document_type' => mb_substr($kind ?? $type?->name ?? 'General', 0, 80)]);
                $document->update(['document_type_id' => $type?->id]);

                return $document;
            });
        } finally {
            File::delete($path);
        }
    }

    private function store(Client $client, User $user, UploadedFile $file, array $data, bool $fromClient = false): ClientDocument
    {
        $metadata = $this->metadata($data, $client);
        $stored = $this->storage->storeClientDocument($client, $file);

        try {
            return ClientDocument::query()->create([
                ...$metadata,
                'from_client' => $fromClient,
                'workspace_id' => $client->workspace_id,
                'client_id' => $client->id,
                'title' => $data['title'] ?? pathinfo(self::displayName($file), PATHINFO_FILENAME),
                'provider' => DocumentSource::Upload,
                'storage_disk' => $stored['disk'],
                'storage_path' => $stored['path'],
                'original_name' => self::displayName($file),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'created_by' => $user->id,
            ]);
        } catch (Throwable $exception) {
            $this->storage->delete($stored['disk'], $stored['path']);

            throw $exception;
        }
    }

    /** A file a client sends through the portal. Only for clients whose record allows it; staff see it at once, other clients never. */
    public function receive(Client $client, User $user, UploadedFile $file, ?string $title = null): ClientDocument
    {
        abort_unless($user->hasPermission('portal.documents.upload', $client->workspace_id) && $user->grantedClients($client->workspace_id)->whereKey($client->id)->exists(), 403);
        if (! $client->allow_uploads) {
            throw ValidationException::withMessages(['file' => 'Sending files is switched off for this account. Ask your account lead.']);
        }
        // Written for the workspace: a client account may not add documents itself.
        $document = DatabaseContext::forWorkspace($client->workspace_id, fn () => tap($this->store($client, $user, $file, ['title' => $title ?: null, 'folder' => DocumentFolder::Other, 'document_type' => 'From the client'], true), fn (ClientDocument $made) => $made->update(['metadata' => [...$made->metadata ?? [], 'client_title' => $made->title]])));
        $this->activity->log(ActivityEvent::DocumentReceived, $client->workspace, $user, $document, ['title' => $document->title, 'size_bytes' => $document->size_bytes]);
        $leader = $this->leaders->for($client);
        $this->notifier->send($client->workspace_id, $leader ? [$leader] : $this->notifier->managers($client->workspace_id), 'document.received', "{$client->name} sent a file: \"{$document->title}\".", "clients/$client->slug?tab=Documents", (string) $document->id);

        return $document;
    }

    /**
     * Stores a reference to a document that lives elsewhere. Google Doc links
     * are only recognised by their host; no Google API is called.
     */
    public function link(Client $client, User $user, array $data, string $source = 'portal', ?DocumentSource $as = null): ClientDocument
    {
        abort_unless($user->can('link', [ClientDocument::class, $client]), 403);
        $document = ClientDocument::query()->create([
            ...$this->metadata($data, $client),
            'workspace_id' => $client->workspace_id,
            'client_id' => $client->id,
            'title' => $data['title'],
            'provider' => $as ?? $this->linkSource($data['external_url']),
            'external_url' => $data['external_url'],
            'created_by' => $user->id,
        ]);

        $this->activity->log(ActivityEvent::DocumentLinked, $client->workspace, $user, $document, [
            'title' => $document->title,
            'folder' => $document->folder->value,
            'source' => $document->provider->value,
        ], $source);

        return $document;
    }

    public function update(ClientDocument $document, User $user, array $data, string $source = 'portal'): ClientDocument
    {
        abort_unless($user->can('update', $document), 403);
        $fields = $document->isUpload() ? ['title', 'folder', 'document_type'] : ['title', 'folder', 'document_type', 'external_url'];

        $document->fill(Arr::only($data, $fields));
        if ($document->isDirty('folder')) {
            $this->folder($document->client, $document->folder);
        }
        $changed = array_keys($document->getDirty());
        // What the client sees changes with these, so it has to be released again.
        $again = $document->visible_to_client && $document->isDirty(['title', 'external_url']);
        if ($again) {
            $document->visible_to_client = false;
        }
        $document->save();
        if ($again) {
            $this->releases->request($document->client, $user, 'document', $document->title, $document->id);
            $document->refresh();
        }

        $this->activity->log(ActivityEvent::DocumentUpdated, $document->workspace, $user, $document, [
            'title' => $document->title,
            'fields' => $changed,
        ], $source);

        return $document;
    }

    /** Sets what a document is. Showing it to the client waits for their Team Leader; hiding it does not. */
    public function classify(ClientDocument $document, User $user, array $data): ClientDocument
    {
        abort_unless($user->can('update', $document), 403);

        return DB::transaction(function () use ($document, $user, $data) {
            if (array_key_exists('document_type_id', $data)) {
                $document->update(['document_type_id' => $data['document_type_id']]);
            }
            if (array_key_exists('visible_to_client', $data) && (bool) $data['visible_to_client'] !== (bool) $document->visible_to_client) {
                if ($data['visible_to_client']) {
                    $this->releases->request($document->client, $user, 'document', $document->title, $document->id);
                } else {
                    $document->update(['visible_to_client' => false]);
                }
            }
            if (($data['visible_to_client'] ?? null) === false) {
                $this->releases->withdraw($document->client, 'document', $document->id);
            }

            return $document->refresh();
        });
    }

    public function delete(ClientDocument $document, User $user, string $source = 'portal'): void
    {
        abort_unless($user->can('delete', $document), 403);
        if (OutboxMessage::query()->where('client_id', $document->client_id)->whereNotIn('status', [OutboxStatus::Sent, OutboxStatus::Simulated, OutboxStatus::Cancelled])->whereJsonContains('document_ids', $document->id)->exists()) {
            throw ValidationException::withMessages(['document' => 'This file is attached to an email in the outbox. Remove it there first.']);
        }
        DB::transaction(function () use ($document, $user, $source): void {
            $this->activity->log(ActivityEvent::DocumentDeleted, $document->workspace, $user, $document, [
                'title' => $document->title,
                'source' => $document->provider->value,
            ], $source);

            $document->delete();
        });

        // The record is gone first so the library never lists a missing file;
        // a failed file removal is logged by the storage service.
        if ($document->isUpload()) {
            $this->storage->delete($document->storage_disk, $document->storage_path);
        }
    }

    public function download(ClientDocument $document, User $user): Response
    {
        abort_unless($user->can('download', $document), 403);

        return $this->storage->download($document);
    }

    private function metadata(array $data, Client $client): array
    {
        return [
            'folder' => $this->folder($client, $data['folder'] ?? DocumentFolder::Other),
            'document_type' => $data['document_type'] ?? 'General',
            'metadata' => [],
        ];
    }

    /** Only the folders chosen for this client can be filled. What is already in another folder stays there. */
    private function folder(Client $client, DocumentFolder|string $folder): DocumentFolder
    {
        $folder = $folder instanceof DocumentFolder ? $folder : DocumentFolder::from($folder);
        if (! in_array($folder, $client->documentFolders(), true)) {
            throw ValidationException::withMessages(['folder' => "This client has no folder \"{$folder->label()}\"."]);
        }

        return $folder;
    }

    private function linkSource(string $url): DocumentSource
    {
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['docs.google.com', 'drive.google.com'], true)
            ? DocumentSource::GoogleDoc
            : DocumentSource::ExternalLink;
    }

    /**
     * The browser-supplied name is only kept for display and download headers.
     */
    public static function displayName(UploadedFile $file): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($file->getClientOriginalName())) ?: 'document';

        return Str::limit($name, 200, '');
    }
}
