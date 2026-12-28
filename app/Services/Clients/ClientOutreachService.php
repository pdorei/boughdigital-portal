<?php

namespace App\Services\Clients;

use App\Enums\AccessStatus;
use App\Enums\ActivityEvent;
use App\Enums\ClientStatus;
use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboxService;
use App\Services\Sales\LeadChecks;
use App\Services\Sales\LeadRefused;
use App\Services\Sales\LeadService;
use App\Services\Sales\ProposalService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Emails staff start from a client record. All of them are outbox drafts, so the Team Leader still approves each one. */
class ClientOutreachService
{
    public function __construct(private OutboxService $outbox, private LeadService $leads, private ProposalService $proposals, private AiService $ai, private ActivityLogger $activity) {}

    /** Asks an archived client whether we can help again. */
    public function followUp(Client $client, User $user): OutboxMessage
    {
        $this->archived($client);
        [$name, $email] = $this->contact($client, $user);
        try {
            $lead = $this->lead($client, $user);
        } catch (LeadRefused) {
            // This email goes through the outbox, which has its own checks. It only misses its place among the leads.
            $lead = null;
        }
        $body = "Hi $name,\n\nIt has been a while since we worked together on content for {$client->name}. How is it going, and is there anything we can help with?\n\nIf it is useful, we can look at how your website ranks today and send you a short plan.\n\nThank you";
        if ($this->ai->isAvailable()) {
            try {
                $body = $this->ai->text('client.follow_up', ['client' => $client->name, 'contact' => $name, 'industry' => $client->industry, 'ended' => $client->ended_at?->format('F Y'), 'guidelines' => app(ClientAiConfigService::class)->asText($client)], $client->workspace_id, $client, $user, maxTokens: 600);
            } catch (ClaudeException) {
                // The standard text is used; the failed run is in the AI log.
            }
        }

        // The proposal made for them goes along, once it can be opened.
        if ($lead?->proposal?->is_public && filled($lead->proposal->content) && ! str_contains($body, "/p/{$lead->proposal->slug}")) {
            $body .= "\n\nWe also wrote down some ideas for your website:\n".route('proposal.show', $lead->proposal->slug);
        }

        return $this->draft($client, $user, $email, 'Checking in', $body, 'follow_up', "follow_up:$client->id");
    }

    /** Puts an archived client in the proposal queue. The lead stays tied to the client, so outreach can never email them directly. */
    public function proposal(Client $client, User $user): LeadProposal
    {
        abort_unless($user->can('view', $client) && $user->hasPermission('sales.leads.create', $client->workspace_id), 403);
        $this->archived($client);

        $lead = $this->lead($client, $user) ?? throw ValidationException::withMessages(['client' => 'Sales already has a lead for this website.']);

        return $this->proposals->queue($lead, $user);
    }

    /** The place of a former client in the lead database, or null when the website belongs to another lead. */
    private function lead(Client $client, User $user): ?Lead
    {
        // Whoever writes the follow-up need not work with leads; the record is made either way.
        return DatabaseContext::forWorkspace($client->workspace_id, fn () => DB::transaction(function () use ($client, $user) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $identity = LeadService::identity($client->name, $client->website_url);
            $existing = Lead::query()->whereBelongsTo($client->workspace)->where(fn ($q) => $q->where('client_id', $client->id)->orWhere('identity', $identity))->orderByRaw('client_id = ? desc nulls last', [$client->id])->with('proposal')->first();
            if ($existing) {
                return $existing->client_id === $client->id ? $existing : null;
            }
            // The former client itself is no obstacle; a block, or another client with the same website, is.
            LeadChecks::admit($client->workspace, $user, ['company' => $client->name, 'website' => LeadService::normaliseWebsite($client->website_url)]);
            $lead = Lead::query()->create([
                'workspace_id' => $client->workspace_id, 'identity' => $identity, 'company' => mb_substr($client->name, 0, 200), 'website' => LeadService::normaliseWebsite($client->website_url), 'country' => $client->country, 'industry' => $client->industry, 'client_id' => $client->id,
                'sales_type_id' => $this->leads->archivedClientType($client->workspace)->id, 'status' => LeadStatus::Queued, 'owner_id' => $user->hasPermission('sales.leads.view', $client->workspace_id) ? $this->leads->defaultOwner($user, $client->workspace) : null, 'created_by' => $user->id,
            ]);
            $this->activity->log(ActivityEvent::LeadCreated, $client->workspace, $user, $lead, ['name' => $lead->company]);

            return $lead;
        }));
    }

    /** Reminds a client about a login we asked for. */
    public function chaseAccess(Client $client, User $user, int $id): OutboxMessage
    {
        abort_unless($user->hasPermission('commercial.access.view', $client->workspace_id), 403);
        $row = $client->accessDetails()->findOrFail($id);
        if ($row->status !== AccessStatus::Requested) {
            throw ValidationException::withMessages(['access' => 'Only access that was requested can be chased.']);
        }
        [$name, $email] = $this->contact($client, $user);

        return $this->draft($client, $user, $email, "Access to {$row->service}", "Hi $name,\n\nWe are still waiting for access to {$row->service}. Could you invite us, or tell us who can? Please do not send passwords by email.\n\nThank you", 'access', "access:$row->id");
    }

    private function draft(Client $client, User $user, string $to, string $subject, string $body, string $source, string $key): OutboxMessage
    {
        $message = $this->outbox->draft($client, $user, ['to' => $to, 'subject' => $subject, 'body' => $body, 'source' => $source, 'source_key' => $key.':'.now()->toDateString()]);
        if (! $message->wasRecentlyCreated) {
            throw ValidationException::withMessages(['email' => 'This email was already drafted today. Find it in the outbox.']);
        }

        return $message;
    }

    /** @return array{string, string} */
    private function contact(Client $client, User $user): array
    {
        abort_unless($user->can('view', $client) && $user->hasPermission('inbox.outbox.create', $client->workspace_id), 403);
        $contact = $client->contacts()->whereNotNull('email')->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['email' => 'Add a contact with an email address to the client first.']);

        return [$contact->name, $contact->email];
    }

    private function archived(Client $client): void
    {
        if ($client->status !== ClientStatus::Archived) {
            throw ValidationException::withMessages(['client' => 'This is for archived clients only.']);
        }
    }
}
