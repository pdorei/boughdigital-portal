<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Enums\EmailSource;
use App\Enums\LeadStatus;
use App\Enums\ProposalStage;
use App\Enums\UserRole;
use App\Jobs\Sales\BuildProposal;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Notifications\PortalNotifier;
use App\Services\Retention\ProviderRetention;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushException;
use App\Services\Web\PageUnavailable;
use App\Services\Web\WebsiteReader;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Proposal pages: a private page per lead at an unguessable, non-indexed address. */
class ProposalService
{
    public const LISTS = ['findings', 'gaps', 'quick_wins', 'plan'];

    /** Missing keywords looked up for one proposal. Each one costs Semrush units. */
    private const GAP_LIMIT = 100;

    public function __construct(private AiService $ai, private ActivityLogger $activity, private PortalNotifier $notifier, private SemrushClient $semrush, private WebsiteReader $websites, private OutreachService $outreach) {}

    /**
     * @param  bool  $automatic  asked for by the finder or an import: with the switch on, the email follows by itself
     * @param  bool  $rebuild  replaces a page that is ready; somebody confirmed that its text may go
     */
    public function queue(Lead $lead, User $user, bool $automatic = false, bool $rebuild = false): LeadProposal
    {
        abort_unless($user->hasPermission('sales.proposals.create', $lead->workspace_id), 403);
        $proposal = LeadProposal::query()->createOrFirst(['lead_id' => $lead->id], [
            'workspace_id' => $lead->workspace_id, 'slug' => $this->slug($lead), 'stage' => ProposalStage::Queued, 'created_by' => $user->id, 'automatic' => $automatic,
        ]);
        if ($rebuild && $proposal->is_public) {
            throw ValidationException::withMessages(['proposal' => 'Make the page private first. People with the link would see the new text before you have.']);
        }
        if ($proposal->wasRecentlyCreated || $proposal->stage === ProposalStage::Blocked || ($rebuild && $proposal->stage === ProposalStage::Ready)) {
            $proposal->update(['stage' => ProposalStage::Queued, 'stage_note' => null]);
            BuildProposal::dispatch($proposal->workspace_id, $proposal->id);
        }

        return $proposal->refresh();
    }

    /** Runs the steps that are possible and says plainly which were not. */
    public function build(LeadProposal $proposal): void
    {
        if ($proposal->stage === ProposalStage::Ready) {
            return;
        }
        $lead = $proposal->lead;
        $missing = [];
        $figures = $this->figures($proposal, $lead, $missing);
        $snapshot = array_filter(['traffic' => $lead->organic_traffic, 'keywords' => $lead->organic_keywords, 'gap' => $lead->keyword_gap, ...$figures], fn ($value) => $value !== null && $value !== []);
        $proposal->update(['semrush_snapshot' => count($snapshot) > 1 ? [...$snapshot, ...$lead->semrush_fields ? ['from_semrush' => true] : []] : null]);
        $review = $this->review($proposal, $lead, $missing);
        $proposal->update(['stage' => ProposalStage::Writing, 'website_review' => [...$review, 'missing' => $missing]]);

        if (! $this->ai->isAvailable()) {
            $this->notWritten($proposal, 'Claude is not connected. Write the proposal by hand, or try again later.');

            return;
        }
        // Semrush does not allow its figures as input for AI without consent. They still appear on the page.
        $semrush = ProviderRetention::aiMayReadSemrush();
        $own = fn (string $field) => $semrush || ! in_array($field, $lead->semrush_fields ?? [], true) ? $lead->$field : null;
        try {
            $list = ['type' => 'array', 'items' => ['type' => 'string']];
            $content = $this->ai->json('sales.proposal', [
                'company' => $lead->company, 'website' => $lead->website, 'industry' => $lead->industry,
                'traffic' => $own('organic_traffic'), 'keywords' => $own('organic_keywords'), 'gap' => $own('keyword_gap'),
                'competitors' => $semrush ? implode(', ', $snapshot['competitors'] ?? []) ?: null : null, 'gap_keywords' => $semrush ? implode(', ', $snapshot['gap_keywords'] ?? []) ?: null : null, 'review' => implode(' ', [...$review['strengths'] ?? [], ...$review['improvements'] ?? []]) ?: null,
            ], [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['headline', ...self::LISTS],
                'properties' => ['headline' => ['type' => 'string'], ...array_fill_keys(self::LISTS, $list)],
            ], $proposal->workspace_id, job: BuildProposal::class);
        } catch (ClaudeException $exception) {
            $this->notWritten($proposal, $exception->getMessage());

            return;
        }
        // Somebody may have written the page by hand while Claude worked. Their text stays.
        if (LeadProposal::query()->whereKey($proposal->id)->value('stage') !== ProposalStage::Writing) {
            return;
        }
        $this->ready($proposal, [...$content, 'booking_url' => $proposal->content['booking_url'] ?? null]);
        if ($proposal->automatic) {
            $this->schedule($proposal, $lead->refresh());
        }
    }

    /** An earlier text is kept: a failed rebuild changes nothing. */
    private function notWritten(LeadProposal $proposal, string $reason): void
    {
        LeadProposal::query()->whereKey($proposal->id)->where('stage', ProposalStage::Writing)->update(['stage' => filled($proposal->content) ? ProposalStage::Ready : ProposalStage::Blocked, 'stage_note' => mb_substr($reason, 0, 300)]);
        $proposal->refresh();
    }

    /**
     * The last step of a search or an import: share the page and plan the email. Only with the switch of the workspace on.
     * With the review on, the page stays private and the email waits until a person approves both.
     */
    private function schedule(LeadProposal $proposal, Lead $lead): void
    {
        $user = User::query()->find($proposal->created_by);
        $settings = $this->outreach->settings($lead->workspace);
        if (! $settings['automatic'] || ! $user?->hasPermission('sales.schedule.update', $lead->workspace) || ! $user->hasPermission('sales.proposals.update', $lead->workspace)) {
            return;
        }
        if (! $lead->email && $lead->contact_form_url) {
            if (! $settings['review']) {
                $this->publish($proposal, $user, true);
            }
            $proposal->update(['stage_note' => 'There is no email address. '.($settings['review'] ? 'Check the page and make it visible, then send it through the contact form of the website.' : 'Send the page through the contact form of the website.')]);

            return;
        }
        if ($problem = $this->outreach->problem($lead)) {
            $proposal->update(['stage_note' => "Not planned: $problem"]);

            return;
        }
        if (! $settings['review']) {
            $this->publish($proposal, $user, true);
        }
        try {
            $email = $this->outreach->firstEmail($lead->load('proposal'));
            $this->outreach->enqueue($lead, $user, $email['subject'], $email['body'], automatic: true);
        } catch (ValidationException $exception) {
            $proposal->update(['is_public' => false, 'stage_note' => mb_substr('Not planned: '.$exception->getMessage(), 0, 300)]);
        }
    }

    /**
     * Fills in what is not on the lead yet. Figures somebody imported or typed are never replaced.
     *
     * @return array{source: string, competitors?: list<string>, gap_keywords?: list<string>, value?: ?int, value_keywords?: int, checked_at?: string}
     */
    private function figures(LeadProposal $proposal, Lead $lead, array &$missing): array
    {
        if (! $lead->website) {
            return ['source' => 'imported'];
        }
        if (! $this->semrush->isConfigured()) {
            $missing[] = 'Semrush is not connected, so only figures on the lead are used.';

            return ['source' => 'imported'];
        }
        if ($blocked = $this->semrush->blocked()) {
            $missing[] = $blocked;

            return ['source' => 'imported'];
        }
        $proposal->update(['stage' => ProposalStage::PullingSemrush]);
        $database = SemrushClient::database($lead->country);
        try {
            if ($lead->organic_traffic === null || $lead->organic_keywords === null) {
                $overview = $this->semrush->overview($lead->website, $database);
                $this->fill($lead, ['organic_traffic' => $overview['traffic'], 'organic_keywords' => $overview['keywords']]);
            }
            $rivals = $this->semrush->competitors($lead->website, $database, 3);
            $gap = $rivals ? $this->semrush->gap($lead->website, $rivals, $database, self::GAP_LIMIT) : [];
            $this->fill($lead, ['keyword_gap' => $rivals ? count($gap) : null]);
            // Searches a month times the price of one click on an ad. Known only for keywords with both figures.
            $priced = array_filter($gap, fn (array $row) => $row['volume'] !== null && $row['cpc'] !== null);

            return ['source' => 'semrush', 'checked_at' => now()->toDateString(), 'competitors' => $rivals, 'gap_keywords' => array_slice(array_column($gap, 'keyword'), 0, 10), 'value_keywords' => count($priced),
                'value' => $priced ? (int) round(array_sum(array_map(fn (array $row) => $row['volume'] * $row['cpc'], $priced))) : null];
        } catch (SemrushException $exception) {
            $missing[] = $exception->getMessage();

            return ['source' => 'imported'];
        }
    }

    /** Puts figures of Semrush where the lead has none, and notes where they came from. */
    private function fill(Lead $lead, array $figures): void
    {
        $new = array_filter($figures, fn (?int $value, string $field) => $value !== null && $lead->$field === null, ARRAY_FILTER_USE_BOTH);
        if ($new) {
            $lead->update([...$new, 'semrush_at' => $lead->semrush_at ?? now(), 'semrush_fields' => array_values(array_unique([...$lead->semrush_fields ?? [], ...array_keys($new)]))]);
        }
    }

    /** Reads the website, asks Claude about it and looks for a way to contact them. */
    private function review(LeadProposal $proposal, Lead $lead, array &$missing): array
    {
        if (! $lead->website) {
            $missing[] = 'The lead has no website to review.';

            return [];
        }
        $proposal->update(['stage' => ProposalStage::ReviewingWebsite]);
        try {
            $site = $this->websites->read($lead->website);
        } catch (PageUnavailable $exception) {
            $missing[] = "The website was not reviewed: {$exception->getMessage()}";

            return [];
        }
        $pages = $this->websites->more($site);
        $review = ['url' => $site['url'], 'pages' => [$site['url'], ...array_column($pages, 'url')], 'checked_at' => now()->toISOString()];
        $site['text'] = mb_substr($site['text'], 0, 6000).implode('', array_map(fn (array $page) => "\n\nPage: {$page['title']}\n{$page['text']}", $pages));
        $site = [...$site, ...array_map(WebsiteReader::withoutAddresses(...), array_intersect_key($site, ['title' => 1, 'description' => 1, 'text' => 1]))];
        if ($this->ai->isAvailable()) {
            $lines = ['type' => 'array', 'items' => ['type' => 'string']];
            try {
                $answer = $this->ai->json('sales.website_review', ['company' => $lead->company, 'industry' => $lead->industry, ...array_intersect_key($site, ['title' => 1, 'description' => 1, 'text' => 1])], [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['strengths', 'improvements'], 'properties' => ['strengths' => $lines, 'improvements' => $lines],
                ], $proposal->workspace_id, job: BuildProposal::class, maxTokens: 1500);
                foreach (['strengths' => 4, 'improvements' => 6] as $part => $most) {
                    $review[$part] = array_values(array_filter(array_map($this->plain(...), array_slice((array) ($answer[$part] ?? []), 0, $most))));
                }
            } catch (ClaudeException $exception) {
                $missing[] = "The website was not reviewed: {$exception->getMessage()}";
            }
        }
        if (! $lead->email) {
            $proposal->update(['stage' => ProposalStage::FindingContact]);
            ['email' => $email, 'form_url' => $form] = $this->websites->contact($site);
            $review['contact_url'] = $form;
            if ($email) {
                $lead->sourceOfEmail(EmailSource::Collected, $site['url'], $proposal->created_by);
            }
            $lead->update(array_filter(['email' => $email, 'contact_form_url' => $lead->contact_form_url ? null : ($form ? mb_substr($form, 0, 500) : null)]));
            if ($email) {
                $review['email'] = $email;
            } else {
                $missing[] = $form ? 'There is no email address. The site has a contact page.' : 'There is no email address, and no contact page was found.';
            }
        }

        return $review;
    }

    public function save(LeadProposal $proposal, User $user, array $content): LeadProposal
    {
        abort_unless($user->hasPermission('sales.proposals.update', $proposal->workspace_id), 403);
        $this->ready($proposal, $content);

        return $proposal;
    }

    public function publish(LeadProposal $proposal, User $user, bool $public): LeadProposal
    {
        abort_unless($user->hasPermission('sales.proposals.update', $proposal->workspace_id), 403);
        if ($public && blank($proposal->content)) {
            throw ValidationException::withMessages(['content' => 'Write the proposal before sharing it.']);
        }
        $proposal->update(['is_public' => $public]);
        if ($public) {
            $this->activity->log(ActivityEvent::ProposalPublished, $proposal->workspace, $user, $proposal, ['name' => $proposal->lead->company]);
        }

        return $proposal;
    }

    /** The waiting list: every lead that was not written to yet, with or without a page. */
    public function pipeline(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        abort_unless($user->hasPermission('sales.proposals.view', $workspace), 403);

        return Pagination::paginate(Lead::query()->whereBelongsTo($workspace)->with(['salesType:id,name', 'proposal'])
            ->withExists(['sends as is_planned' => fn ($q) => $q->whereIn('status', ['queued', 'scheduled', 'sending']), 'messages as is_simulated' => fn ($q) => $q->where('delivery', 'simulated')])
            ->whereIn('status', [LeadStatus::Queued, LeadStatus::ProposalReady])
            // A lead from Upwork is answered on Upwork and gets no page here.
            ->where('identity', 'not like', 'upwork:%')
            // What is being worked on first, then the newest.
            ->orderByRaw('exists (select 1 from lead_proposals where lead_proposals.lead_id = leads.id) desc')->latest('id'), $filters);
    }

    /** @return array{0: ?ProposalStage, 1: ?int} the stage and how far it is, in percent */
    public static function progress(Lead $lead): array
    {
        $stage = $lead->proposal?->stage;
        if ($lead->is_planned && in_array($stage, [null, ProposalStage::Ready, ProposalStage::Blocked], true)) {
            $stage = ProposalStage::Scheduled;
        }

        return [$stage, match ($stage) {
            null => 0,
            ProposalStage::Queued => 5,
            ProposalStage::PullingSemrush => 20,
            ProposalStage::ReviewingWebsite => 40,
            ProposalStage::FindingContact => 60,
            ProposalStage::Writing => 80,
            ProposalStage::Ready => 90,
            ProposalStage::Scheduled => 100,
            ProposalStage::Blocked => null,
        }];
    }

    /** Counts real visits only: not signed-in staff, not link previews and other bots. */
    public function recordView(LeadProposal $proposal, Request $request): void
    {
        $agent = (string) $request->userAgent();
        if ($request->user() || $agent === '' || preg_match('/bot|crawl|spider|preview|facebookexternalhit|slack|whatsapp|curl|wget|python|headless/i', $agent) || $request->headers->get('Purpose') === 'prefetch') {
            return;
        }
        // Test mode reached nobody, so this visit is not the lead opening our email. It counts as a view and no more.
        $simulated = $proposal->lead->onlySimulated();
        DB::transaction(function () use ($proposal, $simulated) {
            $proposal->newQuery()->whereKey($proposal->id)->update(['views' => DB::raw('views + 1'), 'last_viewed_at' => now()]);
            if ($simulated) {
                return;
            }
            $proposal->newQuery()->whereKey($proposal->id)->whereNull('first_viewed_at')->update(['first_viewed_at' => now()]);
            app(LeadService::class)->move($proposal->lead, [LeadStatus::Sent], LeadStatus::Opened);
            $this->outreach->draftAfterView($proposal->lead);
        });
        if ($simulated) {
            return;
        }
        // Once per proposal: the key does not change with later visits.
        $owner = $proposal->lead->owner_id ? [$proposal->lead->owner_id] : $this->notifier->members($proposal->workspace_id, UserRole::Sales);
        $this->notifier->send($proposal->workspace_id, $owner, 'proposal.opened', "{$proposal->lead->company} opened their proposal. A good time to follow up.", 'sales', (string) $proposal->id);
    }

    private function ready(LeadProposal $proposal, array $content): void
    {
        $clean = ['headline' => $this->plain($content['headline'] ?? '')];
        foreach (self::LISTS as $list) {
            $clean[$list] = array_values(array_filter(array_map(fn ($line) => $this->plain($line), array_slice((array) ($content[$list] ?? []), 0, 12))));
        }
        $clean['booking_url'] = LeadService::normaliseWebsite($content['booking_url'] ?? null);
        DB::transaction(function () use ($proposal, $clean): void {
            // Chosen by a person in the library of scored pieces, perhaps while the page was written; it is never dropped.
            if ($examples = LeadProposal::query()->lockForUpdate()->findOrFail($proposal->id)->content['examples'] ?? []) {
                $clean['examples'] = $examples;
            }
            $proposal->update(['content' => $clean, 'stage' => ProposalStage::Ready, 'stage_note' => null]);
        });
        app(LeadService::class)->move($proposal->lead, [LeadStatus::Queued], LeadStatus::ProposalReady);
        // A planned email was approved with the page as it was.
        OutreachReview::hold($proposal->workspace);
    }

    /** The page shows text only, so markup is removed rather than filtered. */
    private function plain(mixed $value): string
    {
        return mb_substr(Str::squish(strip_tags(is_string($value) ? $value : '')), 0, 600);
    }

    private function slug(Lead $lead): string
    {
        return Str::limit(Str::slug($lead->company) ?: 'proposal', 60, '').'-'.Str::lower(Str::random(16));
    }
}
