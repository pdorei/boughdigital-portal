<?php

namespace App\Services\Upwork;

use App\Enums\LeadStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkProposalStatus;
use App\Models\UpworkProposal;
use App\Models\Workspace;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Sales\LeadService;
use App\Services\Upwork\Client\UpworkActivityClient;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkScopeException;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Follows sent proposals on Upwork: replies, outcomes and contracts. It only
 * reads, and keeps states and times, never message text (Upwork allows 24
 * hours of storage at most). A lead only moves forward and never out of a
 * state a person chose.
 */
class UpworkActivityService
{
    /** Upwork's status => the lead status it stands for. An offer still needs a person. */
    private const OUTCOMES = ['Hired' => LeadStatus::Won, 'Declined' => LeadStatus::Lost, 'Withdrawn' => LeadStatus::Lost, 'Offered' => null];

    public function __construct(
        private UpworkCapabilities $capabilities,
        private UpworkActivityClient $client,
        private PlatformIntegrationService $integrations,
        private UpworkLeadService $upworkLeads,
        private LeadService $leads,
    ) {}

    /** One small read that shows whether Upwork allows this capability. Nothing is kept from the answer. */
    public function checkAccess(string $name): void
    {
        $this->open($name, access: false);
        $this->guarded($name, fn () => match ($name) {
            'messages' => $this->client->rooms(1),
            'outcomes' => $this->client->outcomes('Hired', 1),
            'contracts' => $this->client->contracts([$this->knownContract()]),
        });
        $this->remember($name, ['access' => true, 'access_checked_at' => now()->toISOString(), 'last_error' => null]);
    }

    /** @return int how many proposals changed */
    public function read(string $name): int
    {
        $this->open($name);
        $this->remember($name, ['last_run_at' => now()->toISOString()]);
        $changed = $this->guarded($name, fn () => match ($name) {
            'messages' => $this->rooms(),
            'outcomes' => $this->outcomes(),
            'contracts' => $this->contracts(),
        });
        $this->remember($name, ['last_error' => null]);

        return $changed;
    }

    /** The conversation of one proposal, shown once and not stored. */
    public function messages(UpworkProposal $proposal): array
    {
        $this->open('messages');
        if (! $proposal->upwork_room_id) {
            throw ValidationException::withMessages(['messages' => 'No message room was found for this proposal yet.']);
        }
        $data = $this->guarded('messages', fn () => $this->client->stories($proposal->upwork_room_id));

        return array_map(fn (array $story) => [
            'id' => (string) ($story['id'] ?? ''),
            'from' => match (data_get($story, 'user.id')) {
                null => 'Upwork',
                $data['user_id'] => 'You',
                default => 'Client',
            },
            'text' => Str::limit((string) ($story['message'] ?? ''), 5000),
            'at' => $this->time($story['createdDateTime'] ?? null)?->toISOString(),
        ], $data['stories']);
    }

    private function rooms(): int
    {
        $data = $this->client->rooms();
        $sent = $this->sent();
        $changed = 0;
        foreach ($data['rooms'] as $room) {
            if (! $proposal = $this->match($sent, $room['vendorProposal'] ?? null)) {
                continue;
            }
            $author = data_get($room, 'latestStory.user.id');
            // Without knowing who we are, a message cannot be called a reply.
            $replied = $author !== null && filled($data['user_id']) && $author !== $data['user_id'];
            $proposal->forceFill([
                'upwork_room_id' => $room['id'] ?? $proposal->upwork_room_id,
                'upwork_contract_id' => $room['contractId'] ?? $proposal->upwork_contract_id,
                'client_replied_at' => $proposal->client_replied_at ?? ($replied ? $this->time(data_get($room, 'latestStory.createdDateTime')) ?? now() : null),
            ]);
            if ($proposal->isDirty('upwork_contract_id')) {
                $proposal->upwork_contract_state = null;
            }
            $new = $proposal->isDirty('client_replied_at');
            $changed += $proposal->isDirty() ? 1 : 0;
            $proposal->save();
            if ($new) {
                $this->moveLead($proposal, [LeadStatus::Queued, LeadStatus::ProposalReady, LeadStatus::Sent, LeadStatus::Opened], LeadStatus::Replied);
            }
        }

        return $changed;
    }

    private function outcomes(): int
    {
        $sent = $this->sent();
        $changed = 0;
        foreach (self::OUTCOMES as $state => $to) {
            foreach ($this->client->outcomes($state) as $row) {
                $proposal = $this->match($sent, $row);
                if (! $proposal || $proposal->upwork_state === $state) {
                    continue;
                }
                $proposal->forceFill(['upwork_state' => $state])->save();
                $changed++;
                if ($to) {
                    $this->moveLead($proposal, [LeadStatus::Queued, LeadStatus::ProposalReady, LeadStatus::Sent, LeadStatus::Opened, LeadStatus::Replied, LeadStatus::Meeting], $to);
                }
            }
        }

        return $changed;
    }

    /** The longest unchecked contracts first, one request a time. */
    private function contracts(): int
    {
        $rows = UpworkProposal::query()->whereNotNull('upwork_contract_id')
            ->where(fn ($q) => $q->whereNull('upwork_contract_state')->orWhere('upwork_contract_state', '!=', 'CLOSED'))
            ->oldest('updated_at')->limit(UpworkActivityClient::CONTRACT_IDS)->get()->keyBy('upwork_contract_id');
        if ($rows->isEmpty()) {
            return 0;
        }
        $changed = 0;
        $answer = collect($this->client->contracts($rows->keys()->map(fn ($id) => (string) $id)->all()))->keyBy(fn (array $contract) => (string) ($contract['id'] ?? ''));
        foreach ($rows as $id => $proposal) {
            if ($contract = $answer->get((string) $id)) {
                $proposal->forceFill(['upwork_contract_state' => $contract['status'] ?? null]);
                $changed += $proposal->isDirty() ? 1 : 0;
            }
            // Also when Upwork left it out, so it does not keep the others waiting.
            $proposal->forceFill(['updated_at' => now()])->save();
        }

        return $changed;
    }

    /** Upwork lists contracts by id only, so there must be one to ask about. */
    private function knownContract(): string
    {
        return (string) (UpworkProposal::query()->whereNotNull('upwork_contract_id')->latest('id')->value('upwork_contract_id')
            ?? throw ValidationException::withMessages(['capability' => 'No contract is known yet. Contracts are found through message rooms.']));
    }

    private function sent(): Collection
    {
        return UpworkProposal::query()->with('job:id,upwork_job_id,raw')->where('status', UpworkProposalStatus::Sent)->where('sent_at', '>', now()->subMonths(6))->get();
    }

    /** By Upwork's proposal id, or by the job for a proposal that was pasted by hand. */
    private function match(Collection $sent, ?array $row): ?UpworkProposal
    {
        $id = (string) ($row['id'] ?? '');
        $job = (string) data_get($row, 'marketplaceJobPosting.id', '');

        return ($id !== '' ? $sent->firstWhere('upwork_proposal_id', $id) : null)
            ?? ($job !== '' ? $sent->first(fn (UpworkProposal $proposal) => (string) data_get($proposal->job?->raw, 'id') === $job) : null);
    }

    /**
     * The scheduled read works for the platform and sees no leads, so each workspace is asked in its own context.
     *
     * @param  list<LeadStatus>  $from
     */
    private function moveLead(UpworkProposal $proposal, array $from, LeadStatus $to): void
    {
        foreach (Workspace::query()->orderBy('id')->pluck('id') as $workspace) {
            $found = DatabaseContext::forWorkspace($workspace, function () use ($proposal, $from, $to, $workspace): bool {
                $lead = $this->upworkLeads->find($proposal);
                if (! $lead || $lead->workspace_id !== $workspace) {
                    return false;
                }
                if ($this->leads->move($lead, $from, $to) && $to === LeadStatus::Won) {
                    $lead->update(['won_at' => $lead->won_at ?? now()]);
                }

                return true;
            });
            if ($found) {
                return;
            }
        }
    }

    private function open(string $name, bool $access = true): void
    {
        if ($reason = $this->capabilities->lockReason($name, $access)) {
            throw ValidationException::withMessages(['capability' => $reason]);
        }
    }

    /** Records what went wrong and what to do, then lets the caller stop. Nothing is tried again here. */
    private function guarded(string $name, callable $read): mixed
    {
        try {
            return $read();
        } catch (UpworkApiException $exception) {
            $state = ['last_error' => Str::limit($exception->getMessage(), 300)];
            if ($exception instanceof UpworkScopeException) {
                $state += ['access' => false, 'access_checked_at' => now()->toISOString()];
            }
            if ($exception instanceof UpworkAuthenticationException) {
                $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());
            }
            $this->remember($name, $state);

            throw ValidationException::withMessages(['capability' => $state['last_error']]);
        }
    }

    private function remember(string $name, array $state): void
    {
        $current = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting("reads.$name", []);
        $this->integrations->putUpworkSetting("reads.$name", [...$current, ...$state]);
    }

    /** ISO text, or milliseconds as a number. Null when it is neither. */
    private function time(mixed $value): ?CarbonImmutable
    {
        return blank($value) ? null : rescue(fn () => is_numeric($value) ? CarbonImmutable::createFromTimestampMs((int) $value) : CarbonImmutable::parse((string) $value), null, false);
    }
}
