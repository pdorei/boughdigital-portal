<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\LeadProposal;
use App\Services\Sales\OutreachService;
use App\Services\Sales\ProposalService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Pages for people without an account. */
class ProposalPageController extends Controller
{
    public function show(Request $request, string $slug, ProposalService $proposals, OutreachService $outreach): Response
    {
        // Private, unfinished and unknown pages look the same.
        $workspaceId = config('database.rls') ? DB::scalar('select rls_proposal_workspace(?)', [$slug]) : LeadProposal::query()->where('slug', $slug)->value('workspace_id');
        abort_unless($workspaceId, 404);

        return DatabaseContext::forWorkspace($workspaceId, function () use ($request, $slug, $proposals, $outreach) {
            $proposal = LeadProposal::query()->with(['lead', 'workspace'])->where('slug', $slug)->where('is_public', true)->whereNotNull('content')->firstOrFail();
            $proposals->recordView($proposal, $request);

            return $this->page('public.proposal', [
                'company' => $proposal->lead->company, 'content' => $proposal->content, 'figures' => $proposal->semrush_snapshot ?? [],
                'booking' => ($proposal->content['booking_url'] ?? null) ?: $outreach->settings($proposal->workspace)['booking_url'],
            ]);
        });
    }

    public function unsubscribe(Request $request): Response
    {
        return $this->page('public.unsubscribe', ['token' => (string) $request->query('token'), 'done' => null]);
    }

    /** Also answers the one-click unsubscribe that mail programs send, which carries no CSRF token. */
    public function confirmUnsubscribe(Request $request, OutreachService $outreach): Response
    {
        return $this->page('public.unsubscribe', ['token' => '', 'done' => $outreach->unsubscribe((string) $request->input('token', $request->query('token')))]);
    }

    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data)->withHeaders(['X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"]);
    }
}
