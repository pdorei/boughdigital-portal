<?php

namespace App\Services\Messaging;

use App\Enums\DocumentFolder;
use App\Enums\DocumentSource;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\MessageFile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\WhatsAppMedia;
use App\Services\Documents\DocumentService;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Files on messages. Anything sent to a client is a document of that client,
 * so it is part of what the Team Leader approves; files of leads and incoming
 * messages stay with their message until the lead becomes a client.
 */
class MessageFileService
{
    public const MAX_FILES = 10;

    public function __construct(private WorkspaceStorageService $storage, private DocumentService $documents) {}

    /** The same limits as the document library. A WhatsApp reply can also carry a voice note. */
    public static function rules(bool $audio = false): array
    {
        $endings = [...StoreDocumentRequest::ALLOWED_EXTENSIONS, ...$audio ? WhatsAppMedia::AUDIO : []];

        return [
            'files' => ['array', 'max:'.self::MAX_FILES],
            // The content of a voice note is recognised under one of several names.
            'files.*' => [File::types([...$endings, ...$audio ? ['oga', 'opus', 'mpga', 'mp4', 'adts'] : []])->extensions($endings)->max(StoreDocumentRequest::MAX_UPLOAD_KILOBYTES)],
        ];
    }

    /**
     * Saves the message and its files together: if anything fails, no row and no file is left behind.
     *
     * @param  list<UploadedFile>  $files
     */
    public function saveWith(array $files, callable $create, ?callable $after = null): InboxMessage|LeadMessage
    {
        $stored = [];
        try {
            return DB::transaction(function () use ($files, $create, $after, &$stored) {
                $message = $create();
                if (! $message->wasRecentlyCreated) {
                    // Seen before: its files are already stored.
                    return $message;
                }
                foreach ($files as $file) {
                    $stored[] = $place = $this->storage->storeMessageFile($message->workspace_id, $file);
                    $this->record($message, $file, $place);
                }
                $after && $after($message);

                return $message;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $place) {
                $this->storage->delete($place['disk'], $place['path']);
            }
            throw $exception;
        }
    }

    /** A file that arrived after its message. */
    public function attach(InboxMessage $message, UploadedFile $file, string $mime): void
    {
        $place = $this->storage->storeMessageFile($message->workspace_id, $file);
        try {
            $this->record($message, $file, $place, $mime);
        } catch (Throwable $exception) {
            $this->storage->delete($place['disk'], $place['path']);
            throw $exception;
        }
    }

    private function record(InboxMessage|LeadMessage $message, UploadedFile $file, array $place, ?string $mime = null): void
    {
        MessageFile::query()->create([
            'workspace_id' => $message->workspace_id, $message instanceof LeadMessage ? 'lead_message_id' : 'inbox_message_id' => $message->id,
            'storage_disk' => $place['disk'], 'storage_path' => $place['path'], 'original_name' => DocumentService::displayName($file),
            'mime_type' => $mime ?? $file->getMimeType(), 'size_bytes' => $file->getSize(), 'created_by' => $message->created_by,
        ]);
    }

    /**
     * Uploads files as documents of the client and hands their IDs to the email. A failure removes them again.
     *
     * @param  list<UploadedFile>  $files
     */
    public function withDocuments(Client $client, User $user, array $files, callable $use): mixed
    {
        $documents = [];
        try {
            return DB::transaction(function () use ($client, $user, $files, $use, &$documents) {
                foreach ($files as $file) {
                    $documents[] = $this->documents->upload($client, $user, $file, ['folder' => DocumentFolder::Other, 'document_type' => 'Attachment']);
                }

                return $use(array_map(fn (ClientDocument $document) => $document->id, $documents));
            });
        } catch (Throwable $exception) {
            foreach ($documents as $document) {
                $this->storage->delete($document->storage_disk, $document->storage_path);
            }
            throw $exception;
        }
    }

    /** @return list<array{name: string, content: string, mime: ?string}> */
    public function contents(LeadMessage $message): array
    {
        return $message->files()->get()->map(fn (MessageFile $file) => ['name' => $file->original_name, 'content' => $this->storage->disk($file->storage_disk)->get($file->storage_path), 'mime' => $file->mime_type])->all();
    }

    /** The conversation, its files and the shared proposal page go to the new client. Called inside the conversion. */
    public function handOver(Lead $lead, Client $client, User $user): void
    {
        LeadMessage::query()->where('lead_id', $lead->id)->update(['client_id' => $client->id]);
        // Open messages now follow the client's rules: replies wait for the Team Leader.
        InboxMessage::query()->where('lead_id', $lead->id)->update(['client_id' => $client->id, 'lead_id' => null]);

        $add = fn (array $attributes) => ClientDocument::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'document_type' => 'From sales', 'folder' => DocumentFolder::Other, 'metadata' => ['lead_id' => $lead->id], 'created_by' => $user->id, ...$attributes]);
        foreach (MessageFile::query()->whereIn('lead_message_id', $lead->messages()->select('id'))->orWhereIn('inbox_message_id', $lead->messages()->whereNotNull('inbox_message_id')->select('inbox_message_id'))->get() as $file) {
            // A copy: deleting the document later must not empty the old message.
            $copy = $this->storage->copyToClient($client, $file->storage_disk, $file->storage_path);
            DB::afterRollBack(fn () => $this->storage->delete($copy['disk'], $copy['path']));
            $add(['title' => pathinfo($file->original_name, PATHINFO_FILENAME), 'provider' => DocumentSource::Upload, 'storage_disk' => $copy['disk'], 'storage_path' => $copy['path'], 'original_name' => $file->original_name, 'mime_type' => $file->mime_type, 'size_bytes' => $file->size_bytes]);
        }
        if ($lead->proposal?->is_public) {
            $add(['title' => 'Proposal', 'provider' => DocumentSource::ExternalLink, 'external_url' => route('proposal.show', $lead->proposal->slug)]);
        }
    }

    /** The database removes the rows with the lead; the stored files follow once that worked. */
    public function deleteWith(Lead $lead, callable $delete): void
    {
        $files = MessageFile::query()->whereIn('lead_message_id', $lead->messages()->select('id'))->get(['storage_disk', 'storage_path']);
        $delete();
        $files->each(fn (MessageFile $file) => $this->storage->delete($file->storage_disk, $file->storage_path));
    }

    /** What was said before they were a client. */
    public function history(Client $client): Collection
    {
        return LeadMessage::query()->where('client_id', $client->id)->with(['creator:id,name', 'files', 'inboxFiles'])->oldest('id')->get();
    }

    public function download(Workspace $workspace, User $user, int $id, InboxService $inbox): Response
    {
        $file = MessageFile::query()->whereBelongsTo($workspace)->with('leadMessage')->findOrFail($id);
        // A file of a lead's email belongs to the conversation Sales works on, whoever the message is assigned to.
        if ($file->inbox_message_id && ! ($user->hasPermission('sales.leads.view', $workspace) && LeadMessage::query()->where('inbox_message_id', $file->inbox_message_id)->exists())) {
            $inbox->find($workspace, $user, $file->inbox_message_id);
        } else {
            $message = $file->leadMessage ?? LeadMessage::query()->where('inbox_message_id', $file->inbox_message_id)->firstOrFail();
            $client = $message->client_id ? Client::query()->find($message->client_id) : null;
            abort_unless($user->hasPermission('sales.leads.view', $workspace) || ($client && $user->can('view', $client)), 404);
        }

        return $this->storage->downloadFile($file->storage_disk, $file->storage_path, $file->original_name);
    }

    /** @param iterable<MessageFile> $files */
    public static function present(iterable $files, Workspace $workspace): array
    {
        return collect($files)->map(fn (MessageFile $file) => ['id' => $file->id, 'name' => $file->original_name, 'size' => $file->size_bytes, 'mime' => $file->mime_type, 'url' => route('workspace.api.features.message-files.show', ['workspace' => $workspace->slug, 'file' => $file->id], false)])->values()->all();
    }
}
