<?php

namespace App\Services\Connectors;

use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Support\PieceHtml;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Makes a Google Doc from a brief or a text, in a folder per client. Only files made by the portal can be opened by it. */
class GoogleDocsService
{
    private const BRIEF = ['summary' => 'Summary', 'audience' => 'Audience', 'tone' => 'Tone of voice', 'outline' => 'Outline', 'information_gain' => 'Information gain', 'client_data' => 'Questions for the client', 'links' => 'Links and sources'];

    public function __construct(private GoogleApi $google) {}

    public function create(Article $article, User $user, string $kind): string
    {
        abort_unless($user->hasPermission('delivery.workflow.manage', $article->workspace_id) && $user->can('view', $article), 403);
        $field = $kind === 'brief' ? 'brief_doc_url' : 'draft_doc_url';

        // A second click waits, and then finds the link.
        return Cache::lock("google-doc:$article->id:$kind", 90)->block(60, function () use ($article, $kind, $field): string {
            if ($article->refresh()->$field) {
                throw ValidationException::withMessages([$field => 'There is already a document. Remove its link from the brief to make a new one.']);
            }
            $html = $kind === 'brief' ? $this->brief($article) : PieceHtml::from((string) $article->content_body);
            if ($html === '') {
                throw ValidationException::withMessages([$field => $kind === 'brief' ? 'The brief is empty.' : 'The piece has no text yet.']);
            }
            $file = $this->upload($article->workspace_id, ['name' => ($kind === 'brief' ? 'Brief: ' : '').$article->title, 'mimeType' => 'application/vnd.google-apps.document', 'parents' => [$this->folder($article->client)]], '<h1>'.e($article->title)."</h1>$html");
            // Not through the workflow: a link says nothing about the state of the piece.
            Article::query()->whereKey($article->id)->update([$field => $file['webViewLink']]);

            return $file['webViewLink'];
        });
    }

    private function brief(Article $article): string
    {
        $facts = array_filter(['Client' => $article->client->name, 'Due' => $article->due_date?->format('j F Y'), 'Words' => $article->word_target, 'Main keyword' => $article->primary_keyword, 'Other keywords' => implode(', ', $article->secondary_keywords ?? [])]);
        $sections = array_filter(array_intersect_key($article->brief ?? [], self::BRIEF), fn ($text) => is_string($text) && trim($text) !== '');

        return $sections || $article->primary_keyword ? implode('', array_map(fn ($label, $value) => "<p><strong>$label:</strong> ".e((string) $value).'</p>', array_keys($facts), $facts))
            .implode('', array_map(fn ($key, $text) => '<h2>'.self::BRIEF[$key].'</h2>'.PieceHtml::from($text), array_keys($sections), $sections)) : '';
    }

    private function folder(Client $client): string
    {
        if (! $client->google_folder_id) {
            $folder = $this->google->call($client->workspace_id, 'drive.file', 'POST', 'https://www.googleapis.com/drive/v3/files', ['query' => ['fields' => 'id'], 'json' => ['name' => $client->name, 'mimeType' => 'application/vnd.google-apps.folder']], writes: true);
            $client->forceFill(['google_folder_id' => $folder['id']])->saveQuietly();
        }

        return $client->google_folder_id;
    }

    private function upload(int $workspaceId, array $about, string $html): array
    {
        $mark = 'portal-'.Str::random(24);
        $body = "--$mark\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".json_encode($about, JSON_THROW_ON_ERROR)."\r\n--$mark\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<html><body>$html</body></html>\r\n--$mark--";

        return $this->google->call($workspaceId, 'drive.file', 'POST', 'https://www.googleapis.com/upload/drive/v3/files', ['query' => ['uploadType' => 'multipart', 'fields' => 'id,webViewLink'], 'body' => $body, 'type' => "multipart/related; boundary=$mark"], writes: true);
    }
}
