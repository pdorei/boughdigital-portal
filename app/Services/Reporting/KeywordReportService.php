<?php

namespace App\Services\Reporting;

use App\Enums\BillingModel;
use App\Enums\ClientStatus;
use App\Enums\Currency;
use App\Enums\UserRole;
use App\Jobs\Reporting\DraftKeywordReports;
use App\Models\Client;
use App\Models\OutboxMessage;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Delivery\ActionPlanService;
use App\Services\Messaging\OutboxService;
use App\Services\Money\FxService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Services\Retention\ProviderRetention;
use App\Support\PortalLink;
use Carbon\CarbonImmutable;

/**
 * Drafts keyword reports by retainer size (in AUD) and alerts the Team Leader
 * to large moves for the biggest retainers. Reports wait in the outbox for
 * approval. The period is part of the key, so each is drafted once.
 */
class KeywordReportService
{
    private const MOVE = 5;

    public function __construct(private PerformanceService $performance, private OutboxService $outbox, private PortalNotifier $notifier, private ActionPlanService $plans, private FxService $fx, private AiService $ai) {}

    public function draftDue(Workspace $workspace): int
    {
        $today = $this->plans->today($workspace);
        $drafted = 0;
        Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active)->whereHas('commercial', fn ($q) => $q->where('billing_model', BillingModel::Retainer)->where('retainer_fee', '>', 0))
            ->with(['commercial', 'workspace'])->each(function (Client $client) use ($today, &$drafted) {
                $data = $this->performance->dashboard($client);
                // The report is about the keywords somebody follows, not about everything Semrush knows.
                $data['keywords'] = $data['keywords']->where('tracked', true)->values();
                if ($data['keywords']->where('measured', true)->isEmpty()) {
                    return;
                }
                $retainer = $this->retainerAud($client, $today);
                if ($retainer !== null && $retainer > PortalDefaults::get('keyword_cadence.daily_above')) {
                    $this->alertMoves($client, $data);
                }
                foreach ($this->periods($today, $retainer) as $period) {
                    $drafted += $this->draft($client, $data, $period) ? 1 : 0;
                }
            });

        return $drafted;
    }

    /** How often keywords should be checked for this client. Null when there is no exchange rate to judge by. */
    public function cadence(?float $retainerAud): ?string
    {
        return match (true) {
            $retainerAud === null => null,
            $retainerAud < PortalDefaults::get('keyword_cadence.weekly_below') => 'weekly',
            $retainerAud <= PortalDefaults::get('keyword_cadence.daily_above') => 'daily',
            default => 'daily_alerts',
        };
    }

    /** How often this client's keywords are checked; null without a retainer. */
    public function cadenceFor(Client $client, CarbonImmutable $today): ?string
    {
        return $client->commercial?->billing_model === BillingModel::Retainer && $client->commercial->retainer_fee > 0 ? $this->cadence($this->retainerAud($client, $today)) : null;
    }

    /** Every retainer gets a monthly report; from the middle tier up there is a weekly summary too. */
    private function periods(CarbonImmutable $today, ?float $retainer): array
    {
        return array_filter([
            // A few days late is better than not at all, when the server was down on the day itself.
            $today->day <= 3 ? 'monthly:'.$today->subMonth()->format('Y-m') : null,
            $today->dayOfWeekIso <= 3 && in_array($this->cadence($retainer), ['daily', 'daily_alerts'], true) ? 'weekly:'.$today->format('o-W') : null,
        ]);
    }

    private function draft(Client $client, array $data, string $period): bool
    {
        $key = "report:$client->id:$period";
        // This runs every hour; the text is written once.
        if (OutboxMessage::query()->where('workspace_id', $client->workspace_id)->where('source_key', $key)->exists()) {
            return false;
        }
        $contact = $client->contacts()->whereNotNull('email')->orderBy('id')->first();
        if (! $contact) {
            $this->notifier->send($client->workspace_id, [$client->team_leader_id], 'report.no_contact', "The keyword report for {$client->name} has no contact to go to.", "clients/$client->slug", "$client->id:$period");

            return false;
        }
        $label = str_starts_with($period, 'monthly') ? 'monthly' : 'weekly';
        $ranked = $data['keywords']->whereNotNull('position');
        $totals = ['tracked' => $data['keywords']->count(), 'ranked' => $ranked->count(), 'top_10' => $ranked->where('position', '<=', 10)->count(), 'top_3' => $ranked->where('position', '<=', 3)->count()];
        $improved = $data['keywords']->filter(fn ($row) => ($row['change'] ?? 0) > 0)->sortByDesc('change')->take(5)->map(fn ($row) => "- {$row['keyword']}: now position {$row['position']} (up {$row['change']})")->implode("\n");

        $facts = "{$totals['ranked']} of {$totals['tracked']} tracked keywords rank in the top 100. {$totals['top_10']} are in the top 10 and {$totals['top_3']} in the top 3.".($improved ? "\n\nBiggest improvements:\n$improved" : '');

        return $this->outbox->draft($client, null, [
            'to' => $contact->email, 'subject' => "Your $label keyword report", 'source' => 'keyword_report', 'source_key' => $key,
            'body' => "Hi {$contact->name},\n\n".($this->written($client, $label, $facts, $data['keywords']->contains('from_semrush', true)) ?? "Here is your $label keyword report.\n\n$facts")."\n\nYou can see every keyword in your portal:\n".PortalLink::to($client, 'dashboard')."\n\nThank you",
        ])->wasRecentlyCreated;
    }

    /** Claude words the same facts. The Team Leader checks them; without Claude the plain version is used. */
    private function written(Client $client, string $label, string $facts, bool $semrush): ?string
    {
        // Positions of Semrush are no input for Claude without consent. The plain version says the same.
        if (! $this->ai->isAvailable() || ($semrush && ! ProviderRetention::aiMayReadSemrush())) {
            return null;
        }
        try {
            return trim($this->ai->text('reporting.keywords', ['client' => $client->name, 'period' => $label, 'facts' => $facts], $client->workspace_id, $client, job: DraftKeywordReports::class, maxTokens: 700)) ?: null;
        } catch (ClaudeException) {
            return null;
        }
    }

    private function alertMoves(Client $client, array $data): void
    {
        $moves = $data['keywords']->filter(fn ($row) => abs($row['change'] ?? 0) >= self::MOVE);
        if ($moves->isNotEmpty() && $client->team_leader_id) {
            $this->notifier->send($client->workspace_id, $this->notifier->members($client->workspace_id, UserRole::TeamLeader, $client)->intersect([$client->team_leader_id]), 'keywords.moved', "{$moves->count()} keywords for {$client->name} moved by ".self::MOVE.' or more places.', "performance?client=$client->id", "$client->id:{$data['updated_at']}");
        }
    }

    private function retainerAud(Client $client, CarbonImmutable $today): ?float
    {
        $rate = $client->commercial->currency === Currency::Aud ? ['rate' => 1] : $this->fx->forDate($client->commercial->currency, $today);

        return $rate ? (float) $client->commercial->retainer_fee * $rate['rate'] : null;
    }
}
