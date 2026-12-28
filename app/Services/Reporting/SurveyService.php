<?php

namespace App\Services\Reporting;

use App\Enums\ActivityEvent;
use App\Enums\ClientStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientRelease;
use App\Models\ClientReview;
use App\Models\OutboxMessage;
use App\Models\Survey;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Messaging\MessageSettings;
use App\Services\Messaging\OutboundMail;
use App\Services\Messaging\OutboxService;
use App\Services\Notifications\PortalNotifier;
use App\Services\Platform\PortalDefaults;
use App\Support\PortalLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Surveys and review requests: at most one of each per client every six months, the same for every client. */
class SurveyService
{
    public const QUESTIONS = ['quality' => 'Quality of content', 'speed' => 'Speed of delivery', 'communication' => 'Communication', 'results' => 'Results'];

    public const ANSWERS = ['very_good' => 'Very good', 'good' => 'Good', 'ok' => 'OK', 'poor' => 'Poor'];

    public function __construct(private OutboxService $outbox, private PortalNotifier $notifier, private ActivityLogger $activity, private SatisfactionService $satisfaction, private ClientReleaseService $releases) {}

    public function overview(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('reporting.surveys.view', $workspace), 403);
        $months = PortalDefaults::get('survey_months');
        $asked = ClientRelease::query()->whereBelongsTo($workspace)->where('type', 'survey')->where('status', 'waiting')->pluck('id', 'client_id');

        return Client::query()->visibleTo($user, $workspace)->where('status', '!=', 'archived')->with(['workspace', 'surveys' => fn ($q) => $q->latest('id'), 'reviews' => fn ($q) => $q->latest('reviewed_on')])->orderBy('name')->get()->map(function (Client $client) use ($user, $workspace, $months, $asked) {
            $done = $client->surveys->whereNotNull('completed_at')->values();
            $last = $client->surveys->first();

            return [
                'id' => $client->id, 'name' => $client->name, 'nps' => $done->first()?->nps, 'previous' => $done->slice(1)->take(3)->pluck('nps')->values(), 'comment' => $done->first()?->comment,
                'survey_status' => isset($asked[$client->id]) ? 'approval' : ($last && ! $last->completed_at ? 'waiting' : ($last ? 'done' : 'never')), 'survey_due' => ! isset($asked[$client->id]) && (! $last || $last->created_at->lt(now()->subMonths($months))),
                'review' => $client->reviews->first()?->only(['stars', 'text', 'reviewed_on']),
                'rounds' => $done->map(fn (Survey $survey) => ['at' => $survey->completed_at->toISOString(), 'nps' => $survey->nps, 'comment' => $survey->comment, 'answers' => $survey->answers ?? []])->values(),
                'reviews' => $client->reviews->take(20)->map->only(['stars', 'text', 'reviewed_on', 'source'])->values(), 'reviews_count' => $client->reviews->count(), 'stars' => $client->reviews->isEmpty() ? null : round($client->reviews->avg('stars'), 1), 'satisfaction' => $user->hasPermission('reporting.satisfaction.view', $workspace) ? $this->satisfaction->score($client) : null,
            ];
        })->all();
    }

    /** Opens at once for the client's Team Leader; anyone else asks them. */
    public function send(Client $client, User $user): ClientRelease
    {
        $this->authorize($client, $user);

        return DB::transaction(function () use ($client, $user) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $this->ensureDue($client);

            return $this->releases->request($client, $user, 'survey', 'Satisfaction survey');
        });
    }

    /**
     * Every six months each client is asked by itself, once its Team Leader releases it. A new client is not
     * asked in its first six months, and a survey the Team Leader declined is not proposed again before the next round.
     *
     * @return int surveys asked for
     */
    public function askDue(Workspace $workspace): int
    {
        $since = now()->subMonths(PortalDefaults::get('survey_months'));
        $asked = 0;
        Client::query()->whereBelongsTo($workspace)->where('status', ClientStatus::Active)->whereRaw('coalesce(start_date, created_at) <= ?', [$since])
            ->whereDoesntHave('surveys', fn ($query) => $query->where('created_at', '>', $since)->orWhereNull('completed_at'))
            ->whereNotIn('id', ClientRelease::query()->whereBelongsTo($workspace)->where('type', 'survey')->where(fn ($query) => $query->where('status', 'waiting')->orWhere('created_at', '>', $since))->select('client_id'))
            ->with('workspace')->orderBy('id')->each(function (Client $client) use (&$asked): void {
                // Without a portal account nobody could answer.
                if ($this->notifier->members($client->workspace_id, UserRole::Client, $client)->isNotEmpty()) {
                    $this->releases->request($client, null, 'survey', 'Satisfaction survey');
                    $asked++;
                }
            });

        return $asked;
    }

    private function ensureDue(Client $client): void
    {
        if ($client->surveys()->where('created_at', '>', now()->subMonths(PortalDefaults::get('survey_months')))->exists()) {
            throw ValidationException::withMessages(['client' => 'This client was surveyed in the last six months.']);
        }
    }

    /** Called when the Team Leader has released it. */
    public function open(Client $client, User $user): Survey
    {
        return DB::transaction(function () use ($client, $user) {
            $this->ensureDue($client);
            $survey = $client->surveys()->create(['workspace_id' => $client->workspace_id, 'created_by' => $user->id]);
            $this->notifier->send($client->workspace_id, $this->notifier->members($client->workspace_id, UserRole::Client, $client), 'survey.waiting', 'How are we doing? The survey takes two minutes.', 'survey', (string) $survey->id);
            $this->email($client, $user, "survey:$survey->id", 'survey', 'How are we doing?', "Could you spare two minutes to tell us how we are doing? The survey is in your portal:\n".PortalLink::to($client, 'survey'));
            $this->activity->log(ActivityEvent::SurveySent, $client->workspace, $user, $client, ['name' => $client->name]);

            return $survey;
        });
    }

    public function requestReview(Client $client, User $user): void
    {
        $this->authorize($client, $user);
        $link = MessageSettings::reviewUrl($client->workspace)
            ?? throw ValidationException::withMessages(['client' => 'The Google review link of this workspace is not set yet. An Admin can add it under Settings, Messages.']);
        DB::transaction(function () use ($client, $user, $link) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            if (OutboxMessage::query()->whereBelongsTo($client)->where('source', 'review_request')
                // Nobody received a request of test mode, so it does not use up the real one.
                ->when(OutboundMail::isLive(), fn ($query) => $query->whereNot(fn ($query) => $query->simulated()))->where('created_at', '>', now()->subMonths(PortalDefaults::get('survey_months')))->exists()) {
                throw ValidationException::withMessages(['client' => 'This client was asked in the last six months.']);
            }
            $this->email($client, $user, null, 'review_request', 'Would you leave us a review?', "If you have a moment, we would appreciate an honest Google review of our work. You can write it here:\n$link")
                ?? throw ValidationException::withMessages(['client' => 'Add a contact email to this client first.']);
        });
    }

    public function addReview(Client $client, User $user, array $data): ClientReview
    {
        $this->authorize($client, $user);

        return $client->reviews()->create([...$data, 'workspace_id' => $client->workspace_id, 'created_by' => $user->id]);
    }

    public function respond(Client $client, User $user, array $data): Survey
    {
        abort_unless($user->hasPermission('portal.surveys.respond', $client->workspace_id) && $user->grantedClients($client->workspace_id)->whereKey($client->id)->exists(), 403);

        return DB::transaction(function () use ($client, $user, $data) {
            $survey = $client->surveys()->whereNull('completed_at')->latest('id')->lockForUpdate()->first() ?? throw ValidationException::withMessages(['survey' => 'There is no open survey.']);
            $survey->update(['nps' => $data['nps'], 'answers' => $data['answers'], 'comment' => $data['comment'] ?? null, 'completed_at' => now(), 'completed_by' => $user->id]);
            $this->notifier->send($client->workspace_id, [$client->team_leader_id, ...$data['nps'] <= 6 ? $this->notifier->managers($client->workspace_id) : []], 'survey.completed', "{$client->name} answered the survey: {$data['nps']} out of 10.", 'reviews', (string) $survey->id);
            $this->activity->log(ActivityEvent::SurveyCompleted, $client->workspace, $user, $client, ['name' => $client->name]);

            return $survey;
        });
    }

    private function email(Client $client, User $user, ?string $key, string $source, string $subject, string $text): ?OutboxMessage
    {
        $contact = $client->contacts()->whereNotNull('email')->orderBy('id')->first();

        return $contact ? $this->outbox->draft($client, $user, ['to' => $contact->email, 'subject' => $subject, 'body' => "Hi {$contact->name},\n\n$text\n\nThank you", 'source' => $source, 'source_key' => $key]) : null;
    }

    private function authorize(Client $client, User $user): void
    {
        abort_unless($user->hasPermission('reporting.surveys.send', $client->workspace_id) && $user->can('view', $client), 403);
    }
}
