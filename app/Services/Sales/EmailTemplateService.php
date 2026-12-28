<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Models\EmailTemplate;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboundMail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Texts for emails to leads: keep, preview, try on yourself and check before sending. Nothing here writes to a lead. */
class EmailTemplateService
{
    public function __construct(private OutreachService $outreach, private OutboundMail $mail, private AiService $ai, private ActivityLogger $activity) {}

    public function list(Workspace $workspace, User $user): array
    {
        $this->allow($user, $workspace, 'view');

        return EmailTemplate::query()->whereBelongsTo($workspace)->orderBy('name')->get()->map(fn (EmailTemplate $row) => $row->only(['id', 'name', 'subject', 'body']))->all();
    }

    public function save(Workspace $workspace, User $user, array $data, ?int $id = null): void
    {
        $this->allow($user, $workspace, 'update');
        $row = $id ? EmailTemplate::query()->whereBelongsTo($workspace)->findOrFail($id) : new EmailTemplate(['workspace_id' => $workspace->id, 'created_by' => $user->id]);
        $row->fill($data)->save();
        $this->activity->log(ActivityEvent::EmailTemplateSaved, $workspace, $user, null, ['name' => $row->name]);
    }

    public function delete(Workspace $workspace, User $user, int $id): void
    {
        $this->allow($user, $workspace, 'update');
        EmailTemplate::query()->whereBelongsTo($workspace)->findOrFail($id)->delete();
    }

    /** With a real lead, or with an invented example. @return array{subject: string, body: string, open: list<string>} */
    public function preview(Workspace $workspace, User $user, string $subject, string $body, ?Lead $lead = null): array
    {
        $this->allow($user, $workspace, 'view');
        $text = $lead ? $this->outreach->fill($lead, ['subject' => $subject, 'body' => $body]) : EmailText::fill(
            (new Lead)->forceFill(['workspace_id' => $workspace->id, 'company' => 'Example Company', 'contact_name' => 'Alex Example', 'website' => 'https://example.com', 'industry' => 'Example industry', 'city' => 'Melbourne', 'country' => 'Australia'])->setRelation('owner', $user),
            $subject, $body, url('/p/example'), $this->outreach->settings($workspace)['booking_url'], fn () => 'Example Client',
        );

        return [...$text, 'open' => EmailText::open($text['subject'].$text['body'])];
    }

    /** Only ever to the person who asks. @return string how it was delivered */
    public function sendTest(Workspace $workspace, User $user, string $subject, string $body, ?Lead $lead = null): string
    {
        $this->allow($user, $workspace, 'update');
        $text = $this->preview($workspace, $user, $subject, $body, $lead);
        [$signed] = CommercialEmail::sign($workspace->id, $user->email, $text['body']);

        return $this->mail->send($user->email, mb_substr('Test: '.$text['subject'], 0, 200), $signed, workspaceId: $workspace->id);
    }

    /**
     * What to look at before this email goes to the lead. Simple rules always run; Claude adds its view when it
     * is connected. It only advises: a person decides.
     *
     * @return array{blocking: list<string>, advice: list<string>, source: string}
     */
    public function check(Lead $lead, User $user, string $subject, string $body): array
    {
        abort_unless($user->hasPermission('sales.leads.update', $lead->workspace_id), 403);
        $words = str_word_count($body);
        $advice = array_values(array_filter([
            $words > 200 ? "The email has $words words. Short emails are read more often." : null,
            preg_match_all('~https?://~i', $body) > 1 ? 'There is more than one link. One is enough.' : null,
            mb_strlen($subject) > 70 ? 'The subject is long and may be cut off.' : null,
            $subject !== '' && mb_strlen($subject) > 5 && mb_strtoupper($subject) === $subject ? 'The subject is in capital letters.' : null,
            preg_match('/!{2,}|\bfree\b|\bguarantee|\bact now\b/i', "$subject $body") ? 'Words like "free" or "guarantee", or several exclamation marks, can look like spam.' : null,
        ]));
        $result = ['blocking' => array_values(array_filter([$this->outreach->problem($lead), OutreachService::unreadable($lead, "$subject\n$body", $this->outreach->settings($lead->workspace)['review'])])), 'advice' => $advice, 'source' => 'rules'];
        if (! $this->ai->isAvailable()) {
            return $result;
        }
        try {
            $answer = $this->ai->json('sales.check', [
                'company' => $lead->company, 'contact' => $lead->contact_name, 'industry' => $lead->industry, 'website' => $lead->website, 'findings' => implode(' ', array_slice($lead->proposal?->content['findings'] ?? [], 0, 4)) ?: null,
                'clients' => implode(', ', app(PastClientService::class)->matches($lead)) ?: 'none', 'subject' => $subject, 'body' => $body,
            ], ['type' => 'object', 'additionalProperties' => false, 'required' => ['problems'], 'properties' => ['problems' => ['type' => 'array', 'items' => ['type' => 'string']]]], $lead->workspace_id, user: $user, maxTokens: 800);
            $found = array_map(fn ($item) => Str::limit(Str::squish(strip_tags((string) $item)), 300), array_slice(array_filter((array) ($answer['problems'] ?? []), 'is_string'), 0, 8));

            return [...$result, 'advice' => [...$advice, ...array_values(array_filter($found))], 'source' => 'claude'];
        } catch (ClaudeException) {
            return $result;
        }
    }

    /** The text of a template for one lead, ready to be edited. */
    public function use(Lead $lead, User $user, int $id): array
    {
        abort_unless($user->hasPermission('sales.leads.update', $lead->workspace_id), 403);
        $row = EmailTemplate::query()->where('workspace_id', $lead->workspace_id)->find($id) ?? throw ValidationException::withMessages(['template_id' => 'Choose one of the texts of this workspace.']);

        return ['kind' => 'template', ...$this->outreach->fill($lead, $row->only(['subject', 'body'])), 'source' => 'template'];
    }

    private function allow(User $user, Workspace $workspace, string $action): void
    {
        abort_unless($user->hasPermission("sales.schedule.$action", $workspace), 403);
    }
}
