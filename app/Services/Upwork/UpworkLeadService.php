<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\LeadStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\Lead;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Sales\LeadChecks;
use App\Services\Sales\LeadService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts an Upwork proposal into the lead list of one workspace, so a win or a
 * loss is counted with the other sales. Only a Super Admin does this, by hand
 * or by choosing a workspace for sent proposals. The workspace sees the job
 * title, its link and the client's country: never the letter, bid or answers.
 * Replies stay on Upwork, so a person moves the lead from Sent onwards, unless
 * reading from Upwork is approved and switched on (UpworkActivityService).
 */
class UpworkLeadService
{
    private const CLOSED = [UpworkProposalStatus::Rejected, UpworkProposalStatus::Expired];

    public function __construct(private LeadService $leads, private UpworkSettingsService $settings, private ActivityLogger $activity) {}

    public function find(UpworkProposal $proposal): ?Lead
    {
        return Lead::query()->with('workspace:id,name,slug')->where('identity', $this->identity($proposal))->first();
    }

    /** A job is a lead once, in one workspace. Asking again returns the same lead. */
    public function add(UpworkProposal $proposal, Workspace $workspace, User $user): Lead
    {
        abort_unless($user->can('manage-upwork'), 403);

        return DB::transaction(function () use ($proposal, $workspace, $user): Lead {
            $proposal = UpworkProposal::query()->with('job')->lockForUpdate()->findOrFail($proposal->id);

            if ($lead = $this->find($proposal)) {
                if ($lead->workspace_id !== $workspace->id) {
                    throw ValidationException::withMessages(['workspace_id' => "This job is already a lead in {$lead->workspace->name}."]);
                }

                return $lead;
            }
            if (in_array($proposal->status, self::CLOSED, true)) {
                throw ValidationException::withMessages(['workspace_id' => 'A rejected or expired proposal cannot become a lead.']);
            }
            if (! $workspace->is_active) {
                throw ValidationException::withMessages(['workspace_id' => 'Choose an active workspace.']);
            }

            // Nothing of the job itself: Upwork allows its data to be kept for a day only. A website or an
            // address somebody adds later passes the same checks in LeadService.
            $company = "Upwork proposal $proposal->id";
            LeadChecks::admit($workspace, $user, ['company' => $company]);

            $lead = Lead::query()->create([
                'workspace_id' => $workspace->id,
                'identity' => $this->identity($proposal),
                'company' => $company,
                'sales_type_id' => $this->leads->types($workspace)->firstWhere('name', 'Upwork')?->id,
                'status' => $proposal->status === UpworkProposalStatus::Sent ? LeadStatus::Sent : LeadStatus::Queued,
                'last_contact_at' => $proposal->sent_at,
                // The client is on Upwork, so the portal never emails this lead by itself.
                'follow_ups' => false,
                'created_by' => $user->id,
            ]);
            $this->activity->log(ActivityEvent::LeadCreated, $workspace, $user, $lead, ['name' => $lead->company, 'source' => 'upwork']);

            return $lead->load('workspace:id,name,slug');
        });
    }

    /** After a proposal was sent: moves its lead to Sent, or adds it to the chosen workspace. */
    public function sent(UpworkProposal $proposal, User $user): void
    {
        // The proposal is already out. A problem with the lead must not hide that.
        rescue(function () use ($proposal, $user): void {
            if ($lead = $this->find($proposal)) {
                if ($this->leads->move($lead, [LeadStatus::Queued, LeadStatus::ProposalReady], LeadStatus::Sent, $user)) {
                    $lead->update(['last_contact_at' => $proposal->sent_at]);
                }

                return;
            }
            if ($workspace = Workspace::query()->where('is_active', true)->find($this->settings->get('leads.workspace_id'))) {
                $this->add($proposal, $workspace, $user);
            }
        });
    }

    private function identity(UpworkProposal $proposal): string
    {
        return "upwork:$proposal->id";
    }
}
