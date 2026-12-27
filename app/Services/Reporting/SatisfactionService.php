<?php

namespace App\Services\Reporting;

use App\Enums\InboxCategory;
use App\Models\Client;
use App\Models\InboxMessage;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * A 0 to 100 score from up to four inputs. An input without data is left out
 * and named; the others are weighted against each other. With no input there
 * is no score.
 */
class SatisfactionService
{
    public function __construct(private TrafficService $traffic) {}

    public const LABELS = ['nps' => 'Last survey', 'tone' => 'Tone of messages, last 30 days', 'on_time' => 'Delivered on time, last 90 days', 'performance' => 'Traffic or keyword trend'];

    public function score(Client $client): array
    {
        $weights = $this->weights($client->workspace);
        $inputs = ['nps' => $this->nps($client), 'tone' => $this->tone($client), 'on_time' => $this->onTime($client), 'performance' => $this->performance($client)];
        $known = array_filter($inputs, fn ($value) => $value !== null);
        $total = array_sum(array_intersect_key($weights, $known));

        return [
            'score' => $total > 0 ? (int) round(array_sum(array_map(fn ($key) => $known[$key] * $weights[$key], array_keys($known))) / $total) : null,
            'inputs' => array_map(fn ($key) => ['key' => $key, 'label' => self::LABELS[$key], 'value' => $inputs[$key], 'weight' => $weights[$key]], array_keys($inputs)),
            'missing' => array_values(array_intersect_key(self::LABELS, array_filter($inputs, fn ($value) => $value === null))),
        ];
    }

    public function weights(Workspace $workspace): array
    {
        return array_map('intval', [...config('portal.satisfaction_weights'), ...array_intersect_key((array) data_get($workspace->settings, 'satisfaction_weights', []), self::LABELS)]);
    }

    public function saveWeights(Workspace $workspace, User $user, array $weights): array
    {
        abort_unless($user->hasPermission('reporting.satisfaction.update', $workspace), 403);
        DB::transaction(function () use ($workspace, $weights) {
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $fresh->update(['settings' => [...($fresh->settings ?? []), 'satisfaction_weights' => array_map('intval', array_intersect_key($weights, self::LABELS))]]);
        });

        return $this->weights($workspace->refresh());
    }

    private function nps(Client $client): ?int
    {
        $nps = $client->surveys()->whereNotNull('completed_at')->whereNotNull('nps')->latest('completed_at')->value('nps');

        return $nps === null ? null : $nps * 10;
    }

    private function tone(Client $client): ?int
    {
        // Claude rates the tone of each message during triage. Without a rating a message counts as fine unless it is a complaint.
        $messages = InboxMessage::query()->whereBelongsTo($client)->where('needs_review', false)->where('received_at', '>=', now()->subDays(30))->get(['id', 'tone', 'category']);

        return $messages->isEmpty() ? null : (int) round($messages->avg(fn (InboxMessage $message) => $message->tone ?? ($message->category === InboxCategory::Complaint ? 0 : 100)));
    }

    private function onTime(Client $client): ?int
    {
        $pieces = $client->articles()->whereNotNull('stage')->whereNotNull('due_date')->whereNotNull('client_approved_at')->where('client_approved_at', '>=', now()->subDays(90));
        $total = (clone $pieces)->count();

        return $total ? (int) round(100 * (clone $pieces)->whereRaw('submitted_at::date <= due_date')->count() / $total) : null;
    }

    /**
     * Visits when we have them: no change is 50, half as many again (or more) is 100, half (or fewer) is 0.
     * Otherwise the share of keywords whose latest position is no worse than the first one in the last 90 days.
     */
    private function performance(Client $client): ?int
    {
        $trend = $this->traffic->trend($client->id);
        if ($trend !== null) {
            return max(0, min(100, 50 + $trend));
        }
        $held = $total = 0;
        foreach ($client->trackedKeywords()->with(['positions' => fn ($q) => $q->where('date', '>=', now()->subDays(90))->orderBy('date')])->get() as $keyword) {
            if ($keyword->positions->count() < 2) {
                continue;
            }
            $total++;
            $held += ($keyword->positions->last()->position ?? 101) <= ($keyword->positions->first()->position ?? 101) ? 1 : 0;
        }

        return $total ? (int) round(100 * $held / $total) : null;
    }
}
