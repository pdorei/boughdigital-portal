<?php

namespace App\Services\Sales;

use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ExcelFile;
use Illuminate\Support\Facades\DB;

/** How far the leads of a period got, and the lists behind it as a file. */
class SalesResultService
{
    private const STEPS = ['opened', 'replied', 'meeting', 'won'];

    public function __construct(private LeadService $leads) {}

    /** Leads first contacted in the last $days days, by sales type. The rate is the share of those leads. */
    public function results(Workspace $workspace, User $user, int $days): array
    {
        abort_unless($user->hasPermission('sales.leads.view', $workspace), 403);
        // The first real email decides the period; a simulated one reached nobody. A lead from Upwork has no email here, so its last contact counts.
        $first = "coalesce((select min(m.created_at) from lead_messages m where m.lead_id = leads.id and m.direction = 'out' and m.delivery is distinct from 'simulated'), last_contact_at)";
        $rows = Lead::query()->whereBelongsTo($workspace)->toBase()->whereNotIn('status', ['queued', 'proposal_ready'])->whereRaw("$first >= ?", [now()->subDays($days)])
            ->leftJoin('sales_types', 'sales_types.id', '=', 'leads.sales_type_id')->groupBy('sales_types.name')->orderBy('sales_types.name')
            ->select('sales_types.name as type', DB::raw('count(*) as contacted'))
            // Seen means that the proposal page was opened. The portal does not track opened emails.
            ->selectRaw("count(*) filter (where leads.status = 'opened' or exists (select 1 from lead_proposals p where p.lead_id = leads.id and p.first_viewed_at is not null)) as opened")
            ->selectRaw("count(*) filter (where leads.status in ('replied', 'meeting', 'won') or exists (select 1 from lead_messages m where m.lead_id = leads.id and m.direction = 'in')) as replied")
            ->selectRaw("count(*) filter (where leads.status = 'meeting' or leads.meeting_at is not null) as meeting")
            ->selectRaw("count(*) filter (where leads.status = 'won') as won")->get()
            ->map(fn (object $row) => ['type' => $row->type ?? 'No type', 'contacted' => (int) $row->contacted, ...array_map(intval(...), array_intersect_key((array) $row, array_flip(self::STEPS)))]);
        $total = ['type' => 'All types', ...collect(['contacted', ...self::STEPS])->mapWithKeys(fn ($step) => [$step => $rows->sum($step)])->all()];

        return $rows->push($total)->map(fn (array $row) => [...$row, 'rates' => array_combine(self::STEPS, array_map(fn ($step) => $row['contacted'] ? round($row[$step] / $row['contacted'] * 100, 1) : null, self::STEPS))])->all();
    }

    public function resultsFile(Workspace $workspace, User $user, int $days): ExcelFile
    {
        $this->allowExport($workspace, $user);
        $rows = [['Sales type', 'Contacted', 'Proposal seen', 'Seen %', 'Replied', 'Replied %', 'Meeting', 'Meeting %', 'Won', 'Won %']];
        foreach ($this->results($workspace, $user, $days) as $row) {
            $rows[] = [$row['type'], $row['contacted'], ...array_merge(...array_map(fn ($step) => [$row[$step], $row['rates'][$step]], self::STEPS))];
        }

        return new ExcelFile($rows);
    }

    /** The leads that match the filters of the list, in the same order. */
    public function leadsFile(Workspace $workspace, User $user, array $filters): ExcelFile
    {
        $this->allowExport($workspace, $user);
        $rows = [['Company', 'Website', 'Sales type', 'Status', 'Priority score', 'Tier', 'Category', 'City', 'Country', 'Contact', 'Email', 'Email problem', 'Phone', 'Emails sent', 'Proposal views', 'Last contact', 'Meeting', 'Won', 'Monthly value', 'Address source', 'Source note', 'Address added']];
        $query = $this->leads->query($workspace, $user, $filters)->with(['salesType:id,name', 'proposal:id,lead_id,views'])->withCount(['sends as sent_count' => fn ($q) => $q->reallySent()]);
        foreach ($query->limit(20000)->get() as $lead) {
            $rows[] = [
                $lead->company, $lead->website, $lead->salesType?->name, $lead->status->label(), $lead->priority_score, LeadService::tier($lead->priority_score), $lead->industry, $lead->city, $lead->country, $lead->contact_name, $lead->email, $lead->email_problem,
                $lead->phone, $lead->sent_count, (int) $lead->proposal?->views, $lead->last_contact_at?->toDateString(), $lead->meeting_at?->toDateString(), $lead->won_at?->toDateString(), $lead->monthly_value === null ? null : (float) $lead->monthly_value,
                $lead->email_source?->label(), $lead->email_source_note, $lead->email_source_at?->toDateString(),
            ];
        }

        return new ExcelFile($rows);
    }

    private function allowExport(Workspace $workspace, User $user): void
    {
        // Taking the list out is for the people who also bring lists in.
        abort_unless($user->hasPermission('sales.leads.import', $workspace), 403);
    }
}
