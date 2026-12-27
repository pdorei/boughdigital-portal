<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\DeliveryScoreCategory;
use App\Enums\UserRole;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Models\NewsItem;
use App\Services\People\LearningService;
use App\Services\People\WriterMessages;
use App\Services\People\WriterRankingService;
use App\Services\People\WriterReviewService;
use App\Services\People\WriterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\Response;

class PeopleController extends FeatureController
{
    public function __construct(private WriterService $writers, private LearningService $learning, private WriterReviewService $reviews, private WriterRankingService $ranking) {}

    public function writers(Request $request): JsonResponse
    {
        [$topics, $types] = array_values(array_slice(config('writer_preferences'), 0, 2));

        $next = $this->reviews->overview($this->workspace(), $request->user());

        return response()->json(['data' => array_map(fn (array $writer) => [...$writer, 'next' => $next[$writer['id']]['step'] ? $next[$writer['id']]['advice'] : null], $this->writers->list($this->workspace(), $request->user())), 'choices' => ['topics' => $topics, 'types' => $types]]);
    }

    public function writer(Request $request, string $workspace, int $writer): JsonResponse
    {
        return $this->data($this->writers->show($this->workspace(), $request->user(), $writer));
    }

    /** Who suits a topic and type best, without a piece to start from. */
    public function match(Request $request): JsonResponse
    {
        $choices = config('writer_preferences');
        $data = $request->validate(['topic' => ['nullable', Rule::in(reset($choices))], 'type' => ['nullable', Rule::in(next($choices))]]);

        return $this->data($this->writers->match($this->workspace(), $request->user(), $data['topic'] ?? null, $data['type'] ?? null));
    }

    public function updateWriter(Request $request, string $workspace, int $writer): JsonResponse
    {
        $this->writers->update($this->workspace(), $request->user(), $writer, $request->validate([
            'team_leader_id' => ['sometimes', 'nullable', 'integer'], 'word_rate' => ['sometimes', 'nullable', 'numeric', 'between:0,100'], 'hours_per_week' => ['sometimes', 'nullable', 'integer', 'between:0,168'],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'], 'slack' => ['sometimes', 'nullable', 'string', 'max:80'], 'onboarding' => ['sometimes', 'array'], 'onboarding.*' => ['boolean'],
        ]));

        return $this->writer($request, $workspace, $writer);
    }

    public function ranking(Request $request): JsonResponse
    {
        return $this->data($this->ranking->show($this->workspace(), $request->user(), $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null));
    }

    public function confirmRanking(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'writer' => ['required', 'integer']]);
        $this->ranking->confirm($this->workspace(), $request->user(), $data['month'], (int) $data['writer']);

        return $this->data($this->ranking->show($this->workspace(), $request->user(), $data['month']));
    }

    public function review(Request $request, string $workspace, int $writer): JsonResponse
    {
        return $this->data($this->reviews->show($this->workspace(), $request->user(), $writer));
    }

    public function draftStep(Request $request, string $workspace, int $writer): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(WriterMessages::TEXTS))], 'article_id' => ['nullable', 'integer']]);

        return $this->data($this->reviews->draft($this->workspace(), $request->user(), $writer, $data['kind'], isset($data['article_id']) ? (int) $data['article_id'] : null));
    }

    public function addStep(Request $request, string $workspace, int $writer): JsonResponse
    {
        $this->reviews->add($this->workspace(), $request->user(), $writer, $request->validate([
            'kind' => ['required', Rule::in(['note', ...array_keys(WriterMessages::TEXTS)])], 'article_id' => ['nullable', 'integer'], 'note' => ['required_if:kind,note', 'nullable', 'string', 'max:5000'],
            'subject' => ['required_unless:kind,note', 'nullable', 'string', 'max:200'], 'message' => ['required_unless:kind,note', 'nullable', 'string', 'max:10000'],
        ]));

        return $this->review($request, $workspace, $writer)->setStatusCode(201);
    }

    public function changeStep(Request $request, string $workspace, int $writer, int $step): JsonResponse
    {
        $this->reviews->change($this->workspace(), $request->user(), $writer, $step, $request->validate(['subject' => ['required', 'string', 'max:200'], 'message' => ['required', 'string', 'max:10000'], 'note' => ['nullable', 'string', 'max:5000']]));

        return $this->review($request, $workspace, $writer);
    }

    public function stepSent(Request $request, string $workspace, int $writer, int $step): JsonResponse
    {
        $this->reviews->markSent($this->workspace(), $request->user(), $writer, $step);

        return $this->review($request, $workspace, $writer);
    }

    public function own(Request $request): JsonResponse
    {
        return $this->data($this->writers->own($this->workspace(), $request->user()));
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $data = $request->validate(['ratings' => ['present', 'array'], 'favourite_drink' => ['nullable', 'string', 'max:120']]);
        $this->writers->savePreferences($this->workspace(), $request->user(), $data['ratings'], $data['favourite_drink'] ?? null);

        return $this->own($request);
    }

    public function modules(Request $request): JsonResponse
    {
        return $this->data($this->learning->modules($this->workspace(), $request->user()));
    }

    public function module(Request $request, string $workspace, int $module): JsonResponse
    {
        return $this->data($this->learning->module($this->workspace(), $request->user(), $module));
    }

    public function saveModule(Request $request, string $workspace, ?int $module = null): JsonResponse
    {
        $saved = $this->learning->saveModule($this->workspace(), $request->user(), $request->validate([
            'title' => ['required', 'string', 'max:200'], 'format' => ['required', Rule::in(['document', 'video', 'slides'])], 'body' => ['nullable', 'string', 'max:100000'], 'video_url' => ['nullable', 'url:https', 'max:500'],
            'slides' => ['nullable', 'array', 'max:100'], 'slides.*' => ['string', 'max:5000'], 'narration' => ['nullable', 'array', 'max:100'], 'narration.*' => ['nullable', 'string', 'max:5000'], 'score_category' => ['nullable', Rule::enum(DeliveryScoreCategory::class)], 'is_published' => ['boolean'], 'quiz' => ['nullable', 'array', 'max:50'],
            'quiz.*.question' => ['required', 'string', 'max:500'], 'quiz.*.answers' => ['required', 'array', 'between:2,6'], 'quiz.*.answers.*' => ['required', 'string', 'max:300'], 'quiz.*.correct' => ['required', 'integer', 'between:0,5'],
        ]), $module);

        return $this->module($request, $workspace, $saved->id);
    }

    public function draftModule(Request $request, string $workspace): JsonResponse
    {
        $data = $request->validate(['topic' => ['required', 'string', 'max:300'], 'format' => ['sometimes', Rule::in(['document', 'slides', 'video'])]]);
        $module = $this->learning->draftModule($this->workspace(), $request->user(), $data['topic'], $data['format'] ?? 'document');

        return $this->module($request, $workspace, $module->id);
    }

    public function verifyModule(Request $request, string $workspace, int $module): JsonResponse
    {
        $this->learning->verifyModule($this->workspace(), $request->user(), $module);

        return $this->module($request, $workspace, $module);
    }

    public function trackModule(Request $request, string $workspace, int $module): JsonResponse
    {
        return $this->data(['progress' => $this->learning->track($this->workspace(), $request->user(), $module, (int) $request->validate(['slides' => ['required', 'integer', 'between:0,100']])['slides'])]);
    }

    public function submitModule(Request $request, string $workspace, int $module): JsonResponse
    {
        return $this->data($this->learning->submit($this->workspace(), $request->user(), $module, $request->validate(['answers' => ['nullable', 'array'], 'answers.*' => ['integer']])['answers'] ?? null));
    }

    public function policies(Request $request): JsonResponse
    {
        return $this->data($this->learning->policies($this->workspace(), $request->user()));
    }

    public function savePolicy(Request $request, string $workspace, ?int $policy = null): JsonResponse
    {
        $roles = array_map(fn (UserRole $role) => $role->value, array_filter(UserRole::workspaceRoles(), fn ($role) => $role !== UserRole::Client));
        $request->validate(['file' => ['nullable', File::types(StoreDocumentRequest::ALLOWED_EXTENSIONS)->extensions(StoreDocumentRequest::ALLOWED_EXTENSIONS)->max(StoreDocumentRequest::MAX_UPLOAD_KILOBYTES)]]);
        $this->learning->savePolicy($this->workspace(), $request->user(), $request->validate(['title' => ['required', 'string', 'max:200'], 'type' => ['required', Rule::in(['policy', 'procedure', 'document'])], 'audience' => ['required', 'array', 'min:1'], 'audience.*' => [Rule::in($roles)], 'body' => ['nullable', 'string', 'max:100000']]), $policy, $request->file('file'));

        return $this->policies($request);
    }

    public function policyFile(Request $request, string $workspace, int $policy): Response
    {
        return $this->learning->downloadPolicy($this->workspace(), $request->user(), $policy, $request->boolean('waiting'));
    }

    public function decidePolicy(Request $request, string $workspace, int $policy): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'fingerprint' => ['required', 'string', 'size:64'], 'note' => ['nullable', 'string', 'max:500']]);
        $this->learning->decidePolicy($this->workspace(), $request->user(), $policy, $data['fingerprint'], $request->boolean('approve'), $data['note'] ?? null);

        return $this->policies($request);
    }

    public function confirmPolicy(Request $request, string $workspace, int $policy): JsonResponse
    {
        $this->learning->confirmPolicy($this->workspace(), $request->user(), $policy, (int) $request->validate(['version' => ['required', 'integer']])['version']);

        return $this->policies($request);
    }

    public function news(Request $request): JsonResponse
    {
        return $this->page($this->learning->news($this->workspace(), $request->user(), $request->query()), fn (NewsItem $item) => [
            'id' => $item->id, 'title' => $item->title, 'url' => $item->url, 'summary' => $item->summary, 'summary_by' => $item->summary_by, 'tags' => $item->tags ?? [], 'source' => $item->source?->type, 'site' => $item->source ? LearningService::host($item->source->url) : null, 'client' => $item->client?->name, 'published_at' => $item->published_at?->toISOString(),
        ], ['sources' => $this->learning->sources($this->workspace(), $request->user()), 'topics' => $this->learning->topics($this->workspace(), $request->user())]);
    }

    public function addNews(Request $request): JsonResponse
    {
        return $this->data($this->learning->addNews($this->workspace(), $request->user(), $request->validate(['title' => ['required', 'string', 'max:300'], 'url' => ['required', 'url:http,https', 'max:500'], 'summary' => ['nullable', 'string', 'max:2000'], 'text' => ['nullable', 'string', 'max:10000'], 'tags' => ['array', 'max:10'], 'tags.*' => ['string', 'max:40'], 'client_id' => ['nullable', 'integer']]))->only(['id']), 201);
    }

    public function removeNews(Request $request, string $workspace, int $item): JsonResponse
    {
        $this->learning->removeNews($this->workspace(), $request->user(), $item);

        return $this->data(null);
    }

    public function pullNews(Request $request): JsonResponse
    {
        $this->learning->pullNow($this->workspace(), $request->user());

        return $this->data(null);
    }

    public function addSource(Request $request): JsonResponse
    {
        return $this->data($this->learning->addSource($this->workspace(), $request->user(), $request->validate(['url' => ['required', 'url:http,https', 'max:500']])['url'])->only(['id', 'url', 'type']), 201);
    }

    public function removeSource(Request $request, string $workspace, int $source): JsonResponse
    {
        $this->learning->removeSource($this->workspace(), $request->user(), $source);

        return $this->data(null);
    }
}
