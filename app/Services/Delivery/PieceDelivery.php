<?php

namespace App\Services\Delivery;

use App\Enums\DocumentFolder;
use App\Enums\IntegrationProvider;
use App\Jobs\Connectors\SyncTrackerSheets;
use App\Models\Article;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Services\Connectors\GoogleDocsService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Documents\DocumentService;
use App\Services\Messaging\OutboxService;
use App\Support\WordDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Hands an approved piece over the way the client wants it. An email about it still waits for the Team Leader. */
class PieceDelivery
{
    private const LATER = 'The piece becomes Delivered when that email has really been sent.';

    public function __construct(private DeliveryWorkflowService $workflow, private OutboxService $outbox, private GoogleDocsService $documents, private DocumentService $files, private ServiceConnections $connections) {}

    /** @return string what happened, for the person who clicked */
    public function deliver(User $user, Article $article, string $method): string
    {
        if (! in_array('deliver', $this->workflow->actions($user, $article), true)) {
            abort_unless($this->workflow->mayManage($user, $article), 403);
            throw ValidationException::withMessages(['method' => 'A piece is delivered once the client has approved it, and only once.']);
        }
        $this->workflow->allowMethod($article, $method);
        if (in_array($method, ['Google Doc', 'Word document', 'Email'], true)) {
            $this->ensureNoEmail($article);
            $this->to($article);
        }

        return match ($method) {
            'Google Doc' => $this->googleDoc($user, $article),
            'Word document' => $this->word($user, $article),
            'Email' => $this->email($user, $article),
            'Google Sheet' => $this->sheet($user, $article),
            'Upwork message' => $this->record($user, $article, $method, 'Recorded. Copy the text or the Word file into the Upwork message yourself.'),
            'VA upload to WordPress' => $this->queue($user, $article, $method),
        };
    }

    private function googleDoc(User $user, Article $article): string
    {
        if (! $article->draft_doc_url) {
            if (! $this->connections->allows('drive.file', $article->workspace_id)) {
                throw ValidationException::withMessages(['method' => 'Google is not connected. Add the link of the document to the brief, or choose another way.']);
            }
            ServiceConnections::ensureLive();
            $this->documents->create($article, $user, 'draft');
            $article->refresh();
        }
        $this->workflow->chooseDelivery($user, $article, 'Google Doc');
        $this->mail($user, $article, "The finished text is in this Google Doc:\n$article->draft_doc_url");

        return 'The email with the link waits in the outbox. '.self::LATER;
    }

    private function word(User $user, Article $article): string
    {
        $name = Str::limit(Str::slug($article->title), 100, '').'.docx';
        $path = tempnam(sys_get_temp_dir(), 'piece');
        file_put_contents($path, (new WordDocument)->heading($article->title)->piece((string) $article->content_body)->contents());
        try {
            $document = $this->files->upload($article->client, $user, new UploadedFile($path, $name, null, null, true), ['title' => $article->title, 'folder' => DocumentFolder::Content->value]);
        } finally {
            @unlink($path);
        }
        $this->workflow->chooseDelivery($user, $article, 'Word document');
        $this->mail($user, $article, 'The finished text is attached as a Word document.', [$document->id]);

        return 'The email with the Word file waits in the outbox. '.self::LATER;
    }

    private function email(User $user, Article $article): string
    {
        $this->workflow->chooseDelivery($user, $article, 'Email');
        // Marks for headings and bold mean nothing in a plain email.
        $text = preg_replace(['/^#{1,3} /m', '/\*\*(.+?)\*\*/', '/\[([^\]]+)\]\(([^)]+)\)/'], ['', '$1', '$1 ($2)'], (string) $article->content_body);
        $this->mail($user, $article, "Here is the finished text.\n\n$article->title\n\n$text");

        return 'The email with the text waits in the outbox. '.self::LATER;
    }

    private function sheet(User $user, Article $article): string
    {
        if (! $article->client->integrations()->where('provider', IntegrationProvider::GoogleSheet)->exists()) {
            throw ValidationException::withMessages(['method' => 'This client has no tracker sheet connected. Add it under Integrations, or choose another way.']);
        }
        $this->workflow->act($user, $article, 'deliver', ['delivery_method' => 'Google Sheet']);
        SyncTrackerSheets::dispatch($article->workspace_id);

        return 'Delivered. The tracker sheet is updated next.';
    }

    /** Stays in the upload queue until it has its live address. */
    private function queue(User $user, Article $article, string $method): string
    {
        $this->workflow->chooseDelivery($user, $article, $method);

        return 'The piece is in the upload queue.';
    }

    private function record(User $user, Article $article, string $method, string $message): string
    {
        $this->workflow->act($user, $article, 'deliver', ['delivery_method' => $method]);

        return $message;
    }

    /** The email hands the piece over once. Until it leaves, the piece stays approved. */
    private function ensureNoEmail(Article $article): void
    {
        $email = OutboxMessage::query()->where('workspace_id', $article->workspace_id)->where('source_key', DeliveryWorkflowService::deliveryKey($article))->first();
        if ($email) {
            throw ValidationException::withMessages(['method' => $email->isSimulated()
                ? 'The email with this piece was simulated, not sent. The Team Leader can approve it again in the outbox.'
                : 'The email with this piece already waits in the outbox.']);
        }
    }

    /** @return array{0: string, 1: string} checked first, so nothing is prepared without somebody to write to */
    private function to(Article $article): array
    {
        $contact = $article->client->contacts()->whereNotNull('email')->orderBy('id')->first();
        if (! $contact) {
            throw ValidationException::withMessages(['method' => 'This client has no contact with an email address.']);
        }

        return [$contact->name, $contact->email];
    }

    private function mail(User $user, Article $article, string $text, array $documents = []): void
    {
        [$name, $email] = $this->to($article);
        $this->outbox->draft($article->client, $user, [
            'to' => $email, 'subject' => "$article->title: finished", 'body' => "Hi $name,\n\n$text\n\nThank you", 'document_ids' => $documents,
            'source' => 'delivery', 'source_key' => DeliveryWorkflowService::deliveryKey($article), 'article_id' => $article->id,
        ]);
    }
}
