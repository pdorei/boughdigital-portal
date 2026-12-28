<?php

namespace App\Services\Sales;

use App\Enums\PlatformIntegrationProvider;
use App\Jobs\Connectors\FindLeads;
use App\Models\SalesType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\ServiceConnections;
use Illuminate\Validation\ValidationException;

/**
 * Looks for new businesses. The dry run shows what a search does with invented
 * businesses on reserved .example addresses and never saves them. A real
 * search needs Google Places and runs on the queue.
 */
class LeadFinderService
{
    public function __construct(private ServiceConnections $connections) {}

    public function run(Workspace $workspace, User $user, string $query, int $count, bool $dryRun, ?int $salesTypeId = null, bool $prepare = false): array
    {
        abort_unless($user->hasPermission('sales.finder.run', $workspace), 403);
        if (! $dryRun) {
            if (! $this->connections->for(PlatformIntegrationProvider::GooglePlaces, $workspace->id)) {
                throw ValidationException::withMessages(['query' => 'Google Places is not connected for this workspace, so real businesses cannot be searched yet. Use the dry run, or import a list.']);
            }
            $type = SalesType::query()->whereBelongsTo($workspace)->where('is_active', true)->find($salesTypeId) ?? throw ValidationException::withMessages(['sales_type_id' => 'Choose a sales type.']);
            FindLeads::dispatch($workspace->id, $user->id, $query, $count, $type->id, $prepare);

            return ['dry_run' => false, 'queued' => true];
        }

        return [
            'dry_run' => true, 'saved' => 0,
            'steps' => ["Search Google Places for \"$query\"", 'Skip businesses already in the lead database', 'Start with the strongest: most and best reviews, and most traffic when Semrush is connected', config('portal.collect_website_emails') === true ? 'Read each website for its name and an email address or contact form' : 'Read each website for its name and contact form. Email addresses are not saved', "Save up to $count of them as leads", 'Prepare a proposal page for each, if you choose that', ($settings = app(OutreachService::class)->settings($workspace))['automatic'] ? ($settings['review'] ? 'Write the first email. A person approves it with the page before it leaves' : 'Share each page and plan the first email, because automatic sending is on') : 'Nothing is sent: automatic sending is off'],
            'examples' => array_map(fn (int $i) => ['company' => "Example business $i", 'website' => "https://business-$i.example"], range(1, min(3, $count))),
        ];
    }
}
