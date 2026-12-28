<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Enums\ClientStatus;
use App\Enums\EmailSource;
use App\Enums\LeadStatus;
use App\Enums\MessageChannel;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\InboxMessage;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\SalesType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\MessageFileService;
use App\Services\Messaging\OutboundMail;
use App\Services\Notifications\PortalNotifier;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadService
{
    /** Mail hosts anyone can have an address at, so the domain says nothing about the company. */
    public const PUBLIC_MAIL = ['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'yahoo.com.au', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com', 'bigpond.com', 'optusnet.com.au', 'gmx.com', 'mail.com', 'zoho.com'];

    /** From this score on a lead is in this tier; everything below is tier 3. */
    public const TIERS = [1 => 40, 2 => 25, 3 => 0];

    public const FIELDS = ['priority_score', 'company', 'website', 'country', 'city', 'industry', 'contact_name', 'email', 'phone', 'contact_form_url', 'follow_ups', 'sales_type_id', 'owner_id', 'monthly_value', 'organic_traffic', 'organic_keywords', 'keyword_gap', 'notes'];

    public const ARCHIVED_CLIENT = 'Archived client';

    public const DEFAULT_TYPES = ['Upwork', 'Agency outbound', 'Semrush outbound', 'Niche finder', self::ARCHIVED_CLIENT, 'Referral'];

    public function __construct(private ActivityLogger $activity, private OutboundMail $mail, private PortalNotifier $notifier, private MessageFileService $files) {}

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $this->allow($user, $workspace, 'sales.leads.view');

        return Pagination::paginate($this->filtered($workspace, $filters)
            ->with(['salesType:id,name', 'owner:id,name', 'proposal:id,lead_id,slug,stage,views,is_public'])->withCount('messages')
            ->when(LeadStatus::tryFrom((string) ($filters['status'] ?? '')), fn ($q, $status) => $q->where('status', $status))
            ->when(($filters['sort'] ?? '') === 'priority', fn ($q) => $q->orderByRaw('priority_score desc nulls last'))
            ->latest('updated_at')->latest('id'), $filters);
    }

    /** The same leads as the list, for a file. */
    public function query(Workspace $workspace, User $user, array $filters = []): Builder
    {
        $this->allow($user, $workspace, 'sales.leads.view');

        return $this->filtered($workspace, $filters)->when(LeadStatus::tryFrom((string) ($filters['status'] ?? '')), fn ($q, $status) => $q->where('status', $status))
            ->when(($filters['sort'] ?? '') === 'priority', fn ($q) => $q->orderByRaw('priority_score desc nulls last'))->latest('updated_at')->latest('id');
    }

    public static function tier(?int $score): ?int
    {
        return $score === null ? null : array_find_key(self::TIERS, fn (int $from) => $score >= $from);
    }

    /** Columns for the board, each capped so a large database stays quick. Queued and lost leads are in the table only. */
    public function board(Workspace $workspace, User $user, array $filters = []): array
    {
        $this->allow($user, $workspace, 'sales.leads.view');
        $counts = $this->filtered($workspace, $filters)->toBase()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');

        return array_map(function (LeadStatus $status) use ($workspace, $filters, $counts) {
            $within = $status === LeadStatus::Sent ? [LeadStatus::Sent, LeadStatus::Opened] : [$status];

            return [
                'status' => $status->value, 'label' => $status->label(), 'total' => (int) array_sum(array_map(fn (LeadStatus $one) => $counts[$one->value] ?? 0, $within)),
                'leads' => $this->filtered($workspace, $filters)->with(['salesType:id,name', 'proposal:id,lead_id,views'])->whereIn('status', $within)->latest('updated_at')->limit(25)->get(),
            ];
        }, [LeadStatus::ProposalReady, LeadStatus::Sent, LeadStatus::Replied, LeadStatus::Meeting, LeadStatus::Won]);
    }

    public function filterOptions(Workspace $workspace): array
    {
        return [
            'countries' => Lead::query()->whereBelongsTo($workspace)->whereNotNull('country')->distinct()->orderBy('country')->pluck('country'),
            'categories' => Lead::query()->whereBelongsTo($workspace)->whereNotNull('industry')->groupBy('industry')->orderByRaw('count(*) desc')->limit(200)->pluck('industry')->sort()->values(),
            'types' => $this->types($workspace)->map(fn (SalesType $type) => ['value' => $type->id, 'label' => $type->name, 'active' => $type->is_active]),
            'owners' => User::query()->whereIn('id', $this->notifier->members($workspace->id, UserRole::Sales)->merge($this->notifier->members($workspace->id, UserRole::Admin)))->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['value' => $u->id, 'label' => $u->name]),
        ];
    }

    public function types(Workspace $workspace)
    {
        if (! SalesType::query()->whereBelongsTo($workspace)->exists()) {
            SalesType::query()->insertOrIgnore(array_map(fn ($name) => ['workspace_id' => $workspace->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()], self::DEFAULT_TYPES));
        }

        return SalesType::query()->whereBelongsTo($workspace)->orderBy('name')->get();
    }

    /** Added when a workspace keeps its own list, so these leads can always be told apart. */
    public function archivedClientType(Workspace $workspace): SalesType
    {
        return $this->types($workspace)->firstWhere('name', self::ARCHIVED_CLIENT) ?? SalesType::query()->create(['workspace_id' => $workspace->id, 'name' => self::ARCHIVED_CLIENT]);
    }

    public function find(Workspace $workspace, User $user, int $id): Lead
    {
        $this->allow($user, $workspace, 'sales.leads.view');

        return Lead::query()->whereBelongsTo($workspace)->with(['salesType:id,name', 'owner:id,name', 'emailSourceUser:id,name', 'proposal', 'client:id,name,slug', 'messages' => fn ($q) => $q->with(['creator:id,name', 'files', 'inboxFiles'])->oldest('id'), 'sends' => fn ($q) => $q->orderBy('step')])->findOrFail($id);
    }

    public function create(Workspace $workspace, User $user, array $data): Lead
    {
        $this->allow($user, $workspace, 'sales.leads.create');
        $override = LeadChecks::admit($workspace, $user, $data, $data['override_reason'] ?? null);
        $data = $this->prepare($workspace, $data);
        $source = blank($data['email'] ?? null) ? [] : ['email_source' => self::source($data), 'email_source_note' => $data['email_source_note'] ?? null, 'email_source_at' => now(), 'email_source_by' => $user->id];
        $lead = Lead::query()->createOrFirst(
            ['workspace_id' => $workspace->id, 'identity' => self::identity($data['company'], $data['website'] ?? null)],
            [...Arr::only($data, self::FIELDS), ...$source, 'check_override' => $override, 'owner_id' => $data['owner_id'] ?? $this->defaultOwner($user, $workspace), 'status' => LeadStatus::Queued, 'created_by' => $user->id],
        );
        if (! $lead->wasRecentlyCreated) {
            throw ValidationException::withMessages(['website' => "This lead already exists: {$lead->company}."]);
        }
        $this->activity->log(ActivityEvent::LeadCreated, $workspace, $user, $lead, ['name' => $lead->company, ...self::overrideDetails($override)]);

        return $lead->refresh();
    }

    public function update(Lead $lead, User $user, array $data): Lead
    {
        $this->allow($user, $lead->workspace, 'sales.leads.update');
        // Only what changes is checked: an older lead can still be edited, lost or won.
        $text = fn (string $field, ?string $value) => mb_strtolower(trim((string) ($field === 'website' ? (LeadChecks::website($value) ?: $value) : $value)));
        $changes = array_filter(Arr::only($data, ['company', 'website', 'email']), fn ($value, string $field) => filled($value) && $text($field, $value) !== $text($field, $lead->$field), ARRAY_FILTER_USE_BOTH);
        $override = $changes ? LeadChecks::admit($lead->workspace, $user, $changes, $data['override_reason'] ?? null, $lead) : null;
        $data = $this->prepare($lead->workspace, $data);
        $lead->fill(Arr::only($data, self::FIELDS));
        // A figure typed over one of Semrush is the person's own and stays.
        if ($left = array_filter($lead->semrush_fields ?? [], fn (string $field) => ! $lead->isDirty($field))) {
            $lead->semrush_fields = array_values($left);
        } else {
            $lead->fill(['semrush_fields' => null, 'semrush_at' => null]);
        }
        // An Upwork lead without a website stays tied to its job, whatever it is called.
        if ($lead->isDirty(['company', 'website']) && ! ($lead->website === null && str_starts_with($lead->identity, 'upwork:'))) {
            $lead->identity = self::identity($lead->company, $lead->website);
            if (Lead::query()->where('workspace_id', $lead->workspace_id)->where('identity', $lead->identity)->whereKeyNot($lead->id)->exists()) {
                throw ValidationException::withMessages(['website' => 'Another lead already uses this website.']);
            }
        }
        // Another address starts clean. The old one stays blocked when it was final.
        if ($lead->isDirty('email') && mb_strtolower((string) $lead->email) !== mb_strtolower((string) $lead->getOriginal('email'))) {
            $lead->fill(['email_problem' => null, 'email_problem_at' => null]);
            $changed = filled($lead->email);
        }
        // A new address always says where it came from. The same address can be confirmed or corrected.
        if (filled($lead->email) && (($changed ?? false) || ($data['confirm_email'] ?? false) || filled($data['email_source'] ?? null))) {
            $lead->sourceOfEmail(self::source($data), $data['email_source_note'] ?? null, $user->id);
        }
        if ($override) {
            $lead->check_override = $override;
        }
        $from = $lead->status;
        if (isset($data['status'])) {
            $lead->status = LeadStatus::from($data['status']);
            if ($lead->client_id && $lead->status !== LeadStatus::Won) {
                throw ValidationException::withMessages(['status' => 'This lead is already a client.']);
            }
            $lead->won_at = $lead->status === LeadStatus::Won ? ($lead->won_at ?? now()) : null;
            if ($from !== $lead->status && $lead->status === LeadStatus::Meeting) {
                $lead->meeting_at = now();
            }
            if ($from !== $lead->status && in_array($lead->status, [LeadStatus::Replied, LeadStatus::Meeting, LeadStatus::Won, LeadStatus::Lost], true)) {
                OutreachService::stop($lead, "Lead moved to {$lead->status->label()}.");
            }
        }
        $changes = $lead->getDirty();
        $lead->save();
        $this->activity->log(ActivityEvent::LeadUpdated, $lead->workspace, $user, $lead, ['name' => $lead->company, 'fields' => array_keys($changes), ...self::overrideDetails($override), 'status' => $lead->status->value, ...array_key_exists('email_source_at', $changes) ? ['email_source' => $lead->email_source?->value] : [], ...$from !== $lead->status ? ['from' => $from->value, 'to' => $lead->status->value] : []]);

        return $lead;
    }

    /**
     * A step the portal takes by itself, such as "sent" or "opened". It only goes forward from the given
     * statuses, so it never undoes what a person chose meanwhile, and it is recorded like any other change.
     *
     * @param  list<LeadStatus>  $from
     */
    public function move(Lead $lead, array $from, LeadStatus $to, ?User $user = null): bool
    {
        $before = Lead::query()->whereKey($lead->id)->value('status');
        if (! in_array($before, $from, true) || ! Lead::query()->whereKey($lead->id)->where('status', $before)->update(['status' => $to, 'updated_at' => now()])) {
            return false;
        }
        $lead->setAttribute('status', $to)->syncOriginalAttribute('status');
        $this->activity->log(ActivityEvent::LeadUpdated, $lead->workspace, $user, $lead, ['name' => $lead->company, 'from' => $before->value, 'to' => $to->value], $user ? 'portal' : 'system');

        return true;
    }

    public function delete(Lead $lead, User $user): void
    {
        $this->allow($user, $lead->workspace, 'sales.leads.delete');
        if ($lead->client_id || $lead->sends()->reallySent()->exists()) {
            throw ValidationException::withMessages(['lead' => 'This lead has been contacted or converted. Mark it as lost instead so its history is kept.']);
        }
        $this->activity->log(ActivityEvent::LeadDeleted, $lead->workspace, $user, $lead, ['name' => $lead->company]);
        $this->files->deleteWith($lead, fn () => $lead->delete());
    }

    /**
     * Sends from the shared account, or records a reply that was sent elsewhere. In test mode only the simulated
     * message is recorded: the lead was not contacted, so its status and last contact stay as they are.
     */
    public function reply(Lead $lead, User $user, string $body, bool $sentElsewhere = false, array $files = [], ?string $approved = null): LeadMessage
    {
        abort_unless($user->hasPermission('inbox.messages.reply', $lead->workspace_id) || $user->hasPermission('sales.leads.update', $lead->workspace_id), 403);
        if ($lead->client_id) {
            throw ValidationException::withMessages(['body' => 'This lead is now a client. Emails to clients go through the outbox.']);
        }
        // Their own message may be answered. A first email or a follow-up needs an address we can account for.
        $cold = $this->isCold($lead);
        $review = $cold && $this->outreach()->settings($lead->workspace)['review'];
        if (! $sentElsewhere) {
            if (! $lead->email || ! filter_var($lead->email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['body' => 'This lead has no email address. Reply elsewhere and mark it as sent.']);
            }
            if ($problem = CommercialEmail::problem($lead->workspace_id, $lead->email) ?? ($cold ? OutreachService::unconfirmed($lead) : null) ?? OutreachService::unreadable($lead, $body, $review)) {
                throw ValidationException::withMessages(['body' => $problem]);
            }
            // A lead can share an address with a client. Clients are never emailed around the outbox.
            if (self::isClientAddress($lead->workspace_id, $lead->email)) {
                throw ValidationException::withMessages(['body' => 'This address belongs to a client. Emails to clients go through the outbox.']);
            }
            if ($review && blank($approved)) {
                throw ValidationException::withMessages(['approved' => 'Read the email and its page together and approve them first.']);
            }
        }

        // Recorded first and sent last: a failed upload sends nothing, and a failed send records nothing.
        return $this->files->saveWith($files, function () use ($lead, $user, $body, $sentElsewhere, $cold, $approved) {
            $simulated = ! $sentElsewhere && ! OutboundMail::isLive();
            if ($cold && ! $sentElsewhere) {
                $this->outreach()->ensureRoomToday($lead->workspace);
                $this->outreach()->recordFirstContact($lead, $user, $this->subject($lead), $body, $simulated ? 'simulated' : 'mail', $approved);
            }
            if (! $simulated) {
                $lead->update(['last_contact_at' => now()]);
            }
            if ($cold && ! $simulated) {
                $this->move($lead, [LeadStatus::Queued, LeadStatus::ProposalReady], LeadStatus::Sent, $user);
            }
            // What the person wrote takes the place of a planned email, and of a draft when it was real.
            OutreachService::stop($lead, 'Somebody wrote to this lead instead.', drafts: ! $simulated);

            return $lead->messages()->create(['workspace_id' => $lead->workspace_id, 'direction' => 'out', 'channel' => 'email', 'body' => $body, 'delivery' => 'external', 'created_by' => $user->id]);
        }, fn (LeadMessage $message) => $sentElsewhere ?: $message->update(['delivery' => $this->send($lead, $message, $body)]));
    }

    /** In the conversation of the lead's last email, so there is one thread per lead. */
    private function send(Lead $lead, LeadMessage $message, string $body): string
    {
        $answers = $this->answers($lead);
        $subject = $this->subject($lead);
        [$signed, $url] = CommercialEmail::sign($lead->workspace_id, $lead->email, $body);
        $delivery = $this->mail->send($lead->email, $subject, $signed, OutboundMail::isLive() ? $this->files->contents($message) : [], unsubscribeUrl: $url, workspaceId: $lead->workspace_id, answers: $answers, threadId: $lead->thread_id);
        if ($this->mail->threadId) {
            $lead->update(['thread_id' => $this->mail->threadId]);
        }

        return $delivery;
    }

    /** Nobody of this lead wrote to us yet. */
    public function isCold(Lead $lead): bool
    {
        return ! $lead->messages()->where('direction', 'in')->exists();
    }

    /** The message an email from the lead's conversation answers. */
    private function answers(Lead $lead): ?InboxMessage
    {
        return InboxMessage::query()->where('lead_id', $lead->id)->where('channel', MessageChannel::Email)->whereNotNull('mail_id')->latest('id')->first();
    }

    /** The subject of an email written in that conversation. */
    public function subject(Lead $lead): string
    {
        $subject = $this->answers($lead)?->subject;

        return mb_substr('Re: '.($subject ? preg_replace('/^(re:\s*)+/i', '', $subject) : $lead->company), 0, 200);
    }

    private static function overrideDetails(?array $override): array
    {
        return $override ? ['admitted' => $override['checks'], 'reason' => $override['reason']] : [];
    }

    /** What a person said about the origin of an address. */
    private static function source(array $data): EmailSource
    {
        $source = EmailSource::tryFrom((string) ($data['email_source'] ?? ''));
        if (! $source || ! in_array($source, EmailSource::choices(), true)) {
            throw ValidationException::withMessages(['email_source' => 'Choose where this email address came from.']);
        }
        if ($source === EmailSource::Other && blank($data['email_source_note'] ?? null)) {
            throw ValidationException::withMessages(['email_source_note' => 'Describe the source.']);
        }

        return $source;
    }

    /** For a whole file: one source for every address in it. @return array{EmailSource, ?string} */
    public static function sourceOfFile(array $data, string $file): array
    {
        return [self::source($data), mb_substr(filled($data['email_source_note'] ?? null) ? trim($data['email_source_note']) : "File $file", 0, 200)];
    }

    /** Creates the client once, however often it is called. */
    public function convert(Lead $lead, User $user): Client
    {
        $this->allow($user, $lead->workspace, 'sales.leads.convert');

        // Creates a client that Sales may not open afterwards.
        return DatabaseContext::forWorkspace($lead->workspace_id, fn () => DB::transaction(function () use ($lead, $user) {
            $lead = Lead::query()->with('workspace')->lockForUpdate()->findOrFail($lead->id);
            if ($lead->client_id) {
                return $lead->client;
            }
            if ($lead->status !== LeadStatus::Won) {
                throw ValidationException::withMessages(['status' => 'Mark the lead as won before converting it.']);
            }

            $base = Str::slug($lead->company) ?: 'client';
            for ($slug = $base, $n = 2; Client::query()->where('workspace_id', $lead->workspace_id)->where('slug', $slug)->exists(); $n++) {
                $slug = "$base-$n";
            }
            $client = Client::query()->create([
                'workspace_id' => $lead->workspace_id, 'name' => $lead->company, 'slug' => $slug, 'website_url' => $lead->website, 'status' => ClientStatus::Active,
                'country' => $lead->country, 'industry' => $lead->industry, 'sales_type_id' => $lead->sales_type_id, 'start_date' => now()->toDateString(), 'created_by' => $user->id, 'metadata' => ['lead_id' => $lead->id, ...array_filter($lead->only(['city', 'organic_traffic', 'organic_keywords', 'keyword_gap']), fn ($value) => $value !== null)],
            ]);
            if ($lead->contact_name || $lead->email) {
                $client->contacts()->create(['name' => $lead->contact_name ?: $lead->company, 'email' => filter_var($lead->email, FILTER_VALIDATE_EMAIL) ?: null, 'phone' => $lead->phone]);
            }
            $lead->update(['client_id' => $client->id]);
            $this->files->handOver($lead, $client, $user);
            OutreachService::stop($lead, 'Converted to a client.');
            $this->activity->log(ActivityEvent::LeadConverted, $lead->workspace, $user, $lead, ['name' => $lead->company, 'client_id' => $client->id]);
            $this->notifier->send($lead->workspace_id, $this->notifier->managers($lead->workspace_id), 'lead.converted', "{$client->name} is now a client. Set its team leader and commercial terms.", "clients/$client->slug", (string) $lead->id);

            return $client;
        }));
    }

    /** An email that went to a former client through the outbox is part of the history Sales works from. */
    public static function recordClientEmail(Client $client, string $body, string $delivery, ?int $userId): void
    {
        DatabaseContext::forWorkspace($client->workspace_id, function () use ($client, $body, $delivery, $userId): void {
            if ($lead = Lead::query()->where('workspace_id', $client->workspace_id)->where('client_id', $client->id)->latest('id')->first()) {
                $lead->messages()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'direction' => 'out', 'channel' => 'email', 'body' => $body, 'delivery' => $delivery, 'created_by' => $userId]);
                if ($delivery === 'simulated') {
                    return;
                }
                $lead->update(['last_contact_at' => now()]);
                app(self::class)->move($lead, [LeadStatus::Queued, LeadStatus::ProposalReady], LeadStatus::Sent);
            }
        });
    }

    /** Resolved when needed: planning uses the checks of this class. */
    private function outreach(): OutreachService
    {
        return app(OutreachService::class);
    }

    public static function identity(string $company, ?string $website): string
    {
        $host = $website ? parse_url(str_contains($website, '://') ? $website : "https://$website", PHP_URL_HOST) : null;

        return $host ? preg_replace('/^www\./', '', mb_strtolower($host)) : 'name:'.Str::slug($company);
    }

    public static function normaliseWebsite(?string $website): ?string
    {
        $website = trim((string) $website);
        if ($website === '') {
            return null;
        }
        $url = str_contains($website, '://') ? $website : "https://$website";

        return filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : null;
    }

    public static function isSuppressed(int $workspaceId, string $email): bool
    {
        return CommercialEmail::suppression($workspaceId, $email) !== null;
    }

    public static function isClientAddress(int $workspaceId, string $email): bool
    {
        // Asked for the whole workspace: Sales cannot see clients, and a hidden match must not read as "no".
        $email = mb_strtolower(trim($email));
        $domain = substr(strrchr($email, '@') ?: '', 1);

        return DatabaseContext::forWorkspace($workspaceId, function () use ($workspaceId, $email, $domain) {
            // A colleague of a contact is the same client, unless everyone in the world can have such an address.
            $own = $domain !== '' && ! in_array($domain, self::PUBLIC_MAIL, true);
            $clients = Client::query()->where('workspace_id', $workspaceId);

            return (clone $clients)->whereHas('contacts', fn ($q) => $q->whereRaw('lower(email) = ?', [$email])->when($own, fn ($q) => $q->orWhereRaw("split_part(lower(email), '@', 2) = ?", [$domain])))->exists()
                || ($own && (clone $clients)->where('website_url', '!=', '')->pluck('website_url')->contains(fn ($url) => self::identity('', $url) === $domain))
                || User::query()->whereRaw('lower(email) = ?', [$email])->whereHas('memberships', fn ($q) => $q->where('workspace_id', $workspaceId)->where('role', UserRole::Client))->exists();
        });
    }

    public function defaultOwner(User $user, Workspace $workspace): ?int
    {
        return $user->isSuperAdmin() ? null : $user->id;
    }

    private function prepare(Workspace $workspace, array $data): array
    {
        if (array_key_exists('website', $data)) {
            $data['website'] = LeadChecks::website($data['website']) ?: null;
        }
        if (array_key_exists('contact_form_url', $data)) {
            $data['contact_form_url'] = self::normaliseWebsite($data['contact_form_url']);
        }
        if (! empty($data['sales_type_id']) && ! SalesType::query()->whereBelongsTo($workspace)->whereKey($data['sales_type_id'])->exists()) {
            throw ValidationException::withMessages(['sales_type_id' => 'Choose a sales type of this workspace.']);
        }
        if (! empty($data['owner_id']) && ! User::query()->find($data['owner_id'])?->hasPermission('sales.leads.view', $workspace)) {
            throw ValidationException::withMessages(['owner_id' => 'Choose someone who works on leads.']);
        }

        return $data;
    }

    private function filtered(Workspace $workspace, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return Lead::query()->whereBelongsTo($workspace)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('company', "%$search%")->orWhereLike('website', "%$search%")->orWhereLike('industry', "%$search%")->orWhereLike('city', "%$search%")))
            ->when($filters['sales_type_id'] ?? null, fn ($q, $id) => $q->where('sales_type_id', (int) $id))
            ->when($filters['country'] ?? null, fn ($q, $country) => $q->where('country', $country))
            ->when($filters['category'] ?? null, fn ($q, $category) => $q->where('industry', $category))
            ->when(self::TIERS[(int) ($filters['tier'] ?? 0)] ?? null, fn ($q, $from) => $q->where('priority_score', '>=', $from))
            ->when((int) ($filters['tier'] ?? 0) === 3, fn ($q) => $q->whereNotNull('priority_score'))
            ->when(self::TIERS[(int) ($filters['tier'] ?? 0) - 1] ?? null, fn ($q, $below) => $q->where('priority_score', '<', $below))
            ->when($filters['contact'] ?? null, fn ($q, $contact) => match ($contact) {
                'email' => $q->whereNotNull('email'),
                'form' => $q->whereNull('email')->whereNotNull('contact_form_url'),
                'none' => $q->whereNull('email')->whereNull('contact_form_url'),
                'problem' => $q->whereNotNull('email_problem'),
                'unconfirmed' => $q->where('email_source', EmailSource::Unknown),
                default => $q,
            });
    }

    private function allow(User $user, Workspace $workspace, string $permission): void
    {
        abort_unless($user->hasPermission($permission, $workspace), 403);
    }
}
