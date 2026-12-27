<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Support\Tenancy\DatabaseContext;

/**
 * Clients a sales email may name. Nobody is named until someone who manages
 * clients allows it. Sales sees the names only, never the client record.
 */
class PastClientService
{
    /** Words that say nothing about an industry. */
    private const GENERAL = ['services', 'service', 'company', 'business', 'agency', 'group', 'other', 'solutions', 'development', 'management'];

    public function __construct(private ActivityLogger $activity) {}

    /** Allowed clients in the same industry as the lead. @return list<string> */
    public function matches(Lead $lead): array
    {
        $words = self::words($lead->industry);
        if ($words === []) {
            return [];
        }

        return DatabaseContext::forWorkspace($lead->workspace_id, fn () => Client::query()->where('workspace_id', $lead->workspace_id)->where('may_be_named', true)->whereNotNull('industry')->orderBy('name')->get(['id', 'name', 'industry'])
            ->map(fn (Client $client) => ['name' => $client->name, 'shared' => count(array_intersect($words, self::words($client->industry)))])
            ->where('shared', '>', 0)->sortByDesc('shared')->take(3)->pluck('name')->values()->all());
    }

    /** @return list<array{id: int, name: string, industry: ?string, may_be_named: bool}> */
    public function list(Workspace $workspace, User $user): array
    {
        $this->allow($user, $workspace);

        return Client::query()->whereBelongsTo($workspace)->orderBy('name')->get(['id', 'name', 'industry', 'may_be_named'])->map(fn (Client $client) => $client->only(['id', 'name', 'industry', 'may_be_named']))->all();
    }

    public function mark(Workspace $workspace, User $user, int $id, bool $allowed): void
    {
        $this->allow($user, $workspace);
        $client = Client::query()->whereBelongsTo($workspace)->findOrFail($id);
        $client->forceFill(['may_be_named' => $allowed])->save();
        if ($client->wasChanged('may_be_named')) {
            $this->activity->log(ActivityEvent::ClientUpdated, $workspace, $user, $client, ['name' => $client->name, 'fields' => ['may_be_named']]);
            if (! $allowed) {
                // The name was put in when the email was written.
                OutreachSend::query()->whereBelongsTo($workspace)->whereIn('status', ['draft', 'queued', 'scheduled'])->whereRaw("concat_ws(' ', subject, body) ~* ?", ['(^|[^[:alnum:]])'.preg_replace('/[^\p{L}\p{N}\s]/u', '\\\\$0', $client->name).'($|[^[:alnum:]])'])
                    ->update(['status' => 'cancelled', 'failure' => mb_substr("It names $client->name, who may no longer be named.", 0, 300)]);
            }
        }
    }

    private function allow(User $user, Workspace $workspace): void
    {
        // Whole workspace, so only for people who manage every client.
        abort_unless($user->hasPermission('sales.leads.delete', $workspace) && $user->hasPermission('workspace.clients.update', $workspace), 403);
    }

    private static function words(?string $industry): array
    {
        $words = preg_split('/[^\p{L}\d]+/u', mb_strtolower((string) $industry), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) > 2 && ! in_array($word, self::GENERAL, true))));
    }
}
