<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\EmailSource;
use App\Enums\LeadStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Models\SalesType;
use App\Services\Ai\AiService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Messaging\MessageFileService;
use App\Services\Messaging\OutboundMail;
use App\Services\Sales\EmailTemplateService;
use App\Services\Sales\LeadChecks;
use App\Services\Sales\LeadFinderService;
use App\Services\Sales\LeadImportService;
use App\Services\Sales\LeadService;
use App\Services\Sales\OutreachReview;
use App\Services\Sales\OutreachService;
use App\Services\Sales\PastClientService;
use App\Services\Sales\ProposalService;
use App\Services\Workspaces\TeamOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SalesController extends FeatureController
{
    /** Where an email address came from. The service decides when it is needed. */
    private const SOURCE = ['email_source' => ['nullable', 'string', 'max:20'], 'email_source_note' => ['nullable', 'string', 'max:200']];

    public function __construct(private LeadService $leads, private ProposalService $proposals, private OutreachService $outreach) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->leads->list($this->workspace(), $request->user(), $request->query()), $this->summary(...));
    }

    public function overview(Request $request, TeamOverviewService $overview): JsonResponse
    {
        return $this->data($overview->sales($this->workspace(), $request->user()));
    }

    public function board(Request $request): JsonResponse
    {
        return $this->data(array_map(fn ($column) => [...$column, 'leads' => $column['leads']->map($this->summary(...))], $this->leads->board($this->workspace(), $request->user(), $request->query())));
    }

    public function options(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('sales.leads.view', $this->workspace()), 403);

        return $this->data([...$this->leads->filterOptions($this->workspace()), 'email_sources' => EmailSource::options(), 'live' => OutboundMail::isLive(), 'claude' => app(AiService::class)->isAvailable(), 'automatic' => $this->outreach->settings($this->workspace())['automatic'], 'finder' => app(ServiceConnections::class)->for(PlatformIntegrationProvider::GooglePlaces, $this->workspace()->id) !== null, 'statuses' => array_map(fn (LeadStatus $status) => ['value' => $status->value, 'label' => $status->label()], LeadStatus::cases())]);
    }

    public function show(Request $request, string $workspace, int $lead): JsonResponse
    {
        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->data($this->summary($this->leads->create($this->workspace(), $request->user(), $request->validate($this->rules(true)))), 201);
    }

    public function update(Request $request, string $workspace, int $lead): JsonResponse
    {
        $this->leads->update($this->find($request, $lead), $request->user(), $request->validate($this->rules(false)));

        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function destroy(Request $request, string $workspace, int $lead): JsonResponse
    {
        $this->leads->delete($this->find($request, $lead), $request->user());

        return $this->data(null);
    }

    public function reply(Request $request, string $workspace, int $lead): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:20000'], 'sent_elsewhere' => ['boolean'], 'approved' => ['nullable', 'string', 'max:64'], ...MessageFileService::rules()]);
        $this->leads->reply($this->find($request, $lead), $request->user(), self::lines($data['body']), (bool) ($data['sent_elsewhere'] ?? false), $request->file('files', []), $data['approved'] ?? null);

        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function convert(Request $request, string $workspace, int $lead): JsonResponse
    {
        $client = $this->leads->convert($this->find($request, $lead), $request->user());

        return $this->data(['client' => ['id' => $client->id, 'name' => $client->name, 'slug' => $request->user()->can('view', $client) ? $client->slug : null]]);
    }

    public function import(Request $request, LeadImportService $imports): JsonResponse
    {
        abort_unless($request->user()->hasPermission('sales.leads.import', $this->workspace()), 403);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx'], 'preview' => ['boolean'], 'sales_type_id' => [Rule::requiredIf(! $request->boolean('preview')), 'integer'],
            'mapping' => ['nullable', 'array'], 'mapping.*' => ['nullable', 'integer', 'min:0'], 'proposals' => ['boolean'], 'semrush' => ['boolean'],
            'profile_id' => ['nullable', 'integer'], 'remember' => ['nullable', 'string', 'max:120'], ...self::SOURCE,
        ], ['file.extensions' => 'Choose a .csv or .xlsx file. Open an old .xls file in Excel and save it as .xlsx first.']);

        return $this->data($request->boolean('preview')
            ? $imports->preview($this->workspace(), $request->file('file'), $data['mapping'] ?? null, isset($data['profile_id']) ? (int) $data['profile_id'] : null, LeadChecks::isAdmin($request->user(), $this->workspace()))
            : $imports->import($this->workspace(), $request->user(), $request->file('file'), (int) $data['sales_type_id'], $data['mapping'] ?? null, $request->boolean('proposals'), $data['remember'] ?? null, $request->boolean('semrush'), $data));
    }

    public function saveType(Request $request, string $workspace, ?int $type = null): JsonResponse
    {
        abort_unless($request->user()->hasPermission('sales.types.manage', $this->workspace()), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('sales_types')->where('workspace_id', $this->workspace()->id)->ignore($type)], 'is_active' => ['boolean']]);
        $row = $type ? SalesType::query()->whereBelongsTo($this->workspace())->findOrFail($type) : new SalesType(['workspace_id' => $this->workspace()->id]);
        $row->fill($data)->save();

        return $this->data(['value' => $row->id, 'label' => $row->name, 'active' => (bool) ($row->is_active ?? true)]);
    }

    public function queueProposal(Request $request, string $workspace, int $lead): JsonResponse
    {
        $this->proposals->queue($this->find($request, $lead), $request->user(), rebuild: $request->boolean('rebuild'));

        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function saveProposal(Request $request, string $workspace, int $lead): JsonResponse
    {
        $rules = ['headline' => ['required', 'string', 'max:300'], 'booking_url' => ['nullable', 'url:http,https', 'max:500']];
        foreach (ProposalService::LISTS as $list) {
            $rules[$list] = ['nullable', 'array', 'max:12'];
            $rules["$list.*"] = ['nullable', 'string', 'max:600'];
        }
        $content = $request->validate($rules);
        $found = $this->find($request, $lead);
        abort_unless($found->proposal, 404);
        $this->proposals->save($found->proposal, $request->user(), $content);

        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function publishProposal(Request $request, string $workspace, int $lead): JsonResponse
    {
        $found = $this->find($request, $lead);
        abort_unless($found->proposal, 404);
        $this->proposals->publish($found->proposal, $request->user(), $request->validate(['public' => ['required', 'boolean']])['public']);

        return $this->data($this->detail($this->find($request, $lead)));
    }

    public function pipeline(Request $request): JsonResponse
    {
        return $this->page($this->proposals->pipeline($this->workspace(), $request->user(), $request->query()), function (Lead $lead) {
            [$stage, $progress] = ProposalService::progress($lead);

            return [
                'id' => $lead->id, 'lead_id' => $lead->id, 'company' => $lead->company, 'website' => $lead->website, 'type' => $lead->salesType?->name, 'stage' => $stage?->value ?? 'none', 'stage_label' => $stage?->label() ?? 'No page yet', 'progress' => $progress,
                'note' => $lead->proposal?->stage_note, 'simulated' => (bool) $lead->is_simulated, 'contact' => $lead->email ? 'email' : ($lead->contact_form_url ? 'form' : null), 'updated_at' => ($lead->proposal ?? $lead)->updated_at?->toISOString(),
            ];
        });
    }

    public function schedule(Request $request): JsonResponse
    {
        return $this->data($this->outreach->today($this->workspace(), $request->user()));
    }

    public function updateSchedule(Request $request): JsonResponse
    {
        $this->outreach->updateSettings($this->workspace(), $request->user(), $request->validate([
            'daily_limit' => ['required', 'integer', 'between:'.implode(',', config('portal.sales.daily_limits'))], 'weekends' => ['required', 'boolean'], 'automatic' => ['sometimes', 'boolean'], 'review' => ['sometimes', 'boolean'], 'booking_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
            'steps' => ['sometimes', 'array', 'between:1,4'], 'steps.*' => ['array:days,subject,body'], 'steps.0.days' => ['sometimes', 'integer', 'in:0'], 'steps.*.days' => ['required', 'integer', 'between:0,60', $this->laterThanBefore(...)],
            'steps.*.subject' => ['required', 'string', 'max:200'], 'steps.*.body' => ['required', 'string', 'max:5000'],
            'warmup' => ['sometimes', 'array:enabled,start,days'], 'warmup.enabled' => ['required_with:warmup', 'boolean'], 'warmup.start' => ['required_with:warmup', 'integer', 'between:1,100'], 'warmup.days' => ['required_with:warmup', 'integer', 'between:1,90'],
        ]));

        return $this->schedule($request);
    }

    public function pause(Request $request): JsonResponse
    {
        $this->outreach->pause($this->workspace(), $request->user(), $request->validate(['paused' => ['required', 'boolean']])['paused']);

        return $this->schedule($request);
    }

    public function enqueue(Request $request, string $workspace, int $lead): JsonResponse
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:20000']]);
        $this->outreach->enqueue($this->find($request, $lead), $request->user(), $data['subject'], $data['body']);

        return $this->data($this->detail($this->find($request, $lead)));
    }

    /** What a first email written by hand looks like to the reader, before it is approved and sent. */
    public function reviewText(Request $request, string $workspace, int $lead, OutreachReview $review): JsonResponse
    {
        $body = $request->validate(['body' => ['required', 'string', 'max:20000']])['body'];
        $found = $this->find($request, $lead);

        return $this->data($review->show($found, $request->user(), $this->leads->subject($found), self::lines($body)));
    }

    public function reviewSend(Request $request, string $workspace, int $send, OutreachReview $review): JsonResponse
    {
        return $this->data($this->reviewed($review, $this->send($send), $request));
    }

    public function approveSend(Request $request, string $workspace, int $send, OutreachReview $review): JsonResponse
    {
        $review->approve($this->send($send), $request->user(), $request->validate(['approved' => ['required', 'string', 'max:64']])['approved']);

        return $this->schedule($request);
    }

    public function rewriteSend(Request $request, string $workspace, int $send, OutreachReview $review): JsonResponse
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:20000']]);

        return $this->data($this->reviewed($review, $review->rewrite($this->send($send), $request->user(), $data['subject'], $data['body']), $request));
    }

    /** A form with files arrives with other line ends than JSON. The approved text and the sent text have to be the same. */
    private static function lines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private function reviewed(OutreachReview $review, OutreachSend $send, Request $request): array
    {
        return $review->show($this->find($request, $send->lead_id), $request->user(), $send->subject, $send->body, $send);
    }

    private function send(int $id): OutreachSend
    {
        return OutreachSend::query()->whereBelongsTo($this->workspace())->findOrFail($id);
    }

    /** Text for the message box. Nothing is saved or sent. */
    public function draft(Request $request, string $workspace, int $lead): JsonResponse
    {
        $template = $request->validate(['template_id' => ['nullable', 'integer']])['template_id'] ?? null;
        $lead = $this->find($request, $lead);

        return $this->data($template ? app(EmailTemplateService::class)->use($lead, $request->user(), (int) $template) : $this->outreach->suggest($lead, $request->user()));
    }

    public function cancelSend(Request $request, string $workspace, int $send): JsonResponse
    {
        $this->outreach->cancel($this->send($send), $request->user());

        return $this->schedule($request);
    }

    public function finder(Request $request, LeadFinderService $finder): JsonResponse
    {
        $data = $request->validate(['query' => ['required', 'string', 'max:200'], 'count' => ['required', 'integer', 'between:1,60'], 'dry_run' => ['required', 'boolean'], 'sales_type_id' => ['required_if:dry_run,false', 'nullable', 'integer'], 'proposals' => ['sometimes', 'boolean']]);

        return $this->data($finder->run($this->workspace(), $request->user(), $data['query'], $data['count'], $data['dry_run'], $data['sales_type_id'] ?? null, $data['proposals'] ?? false));
    }

    private function laterThanBefore(string $attribute, mixed $value, \Closure $fail): void
    {
        $index = (int) explode('.', $attribute)[1];
        if ($index > 0 && (int) $value <= (int) request('steps.'.($index - 1).'.days')) {
            $fail('Each email has to be later than the one before.');
        }
    }

    private function find(Request $request, int $id): Lead
    {
        return $this->leads->find($this->workspace(), $request->user(), $id);
    }

    private function rules(bool $creating): array
    {
        return [
            'company' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'], 'website' => ['sometimes', 'nullable', 'string', 'max:255'], 'country' => ['sometimes', 'nullable', 'string', 'max:80'], 'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:120'], 'contact_name' => ['sometimes', 'nullable', 'string', 'max:160'], 'email' => ['sometimes', 'nullable', 'email', 'max:255'], 'phone' => ['sometimes', 'nullable', 'string', 'max:40'], 'contact_form_url' => ['sometimes', 'nullable', 'string', 'max:500'], 'follow_ups' => ['sometimes', 'boolean'],
            'sales_type_id' => ['sometimes', 'nullable', 'integer'], 'owner_id' => ['sometimes', 'nullable', 'integer'], 'monthly_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'organic_traffic' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2000000000'], 'organic_keywords' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2000000000'], 'keyword_gap' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2000000000'],
            'priority_score' => ['sometimes', 'nullable', 'integer', 'between:0,1000'], 'notes' => ['sometimes', 'nullable', 'string', 'max:10000'], 'override_reason' => ['nullable', 'string', 'min:5', 'max:300'], ...self::SOURCE, ...$creating ? [] : ['confirm_email' => ['sometimes', 'boolean'], 'status' => ['sometimes', Rule::enum(LeadStatus::class)]],
        ];
    }

    private function summary(Lead $lead): array
    {
        return [
            ...$lead->only(['id', 'company', 'website', 'country', 'city', 'industry', 'contact_name', 'email', 'contact_form_url', 'monthly_value', 'organic_traffic', 'organic_keywords', 'keyword_gap', 'client_id', 'priority_score', 'email_problem']), 'email_unconfirmed' => $lead->email_source === EmailSource::Unknown, 'tier' => LeadService::tier($lead->priority_score), 'status' => $lead->status->value, 'status_label' => $lead->status->label(),
            'type' => $lead->salesType?->name, 'owner' => $lead->relationLoaded('owner') ? $lead->owner?->name : null, 'views' => $lead->relationLoaded('proposal') ? $lead->proposal?->views : null, 'messages_count' => $lead->messages_count,
            'proposal_url' => $lead->relationLoaded('proposal') && $lead->proposal?->is_public && $lead->proposal->slug ? route('proposal.show', $lead->proposal->slug) : null, 'has_proposal' => $lead->relationLoaded('proposal') && $lead->proposal !== null, 'last_contact_at' => $lead->last_contact_at?->toISOString(), 'updated_at' => $lead->updated_at?->toISOString(),
        ];
    }

    private function detail(Lead $lead): array
    {
        $user = request()->user();
        $proposal = $user->hasPermission('sales.proposals.view', $lead->workspace_id) ? $lead->proposal : null;

        return [
            ...$this->summary($lead), ...$lead->only(['phone', 'notes', 'sales_type_id', 'owner_id', 'follow_ups', 'email_source_note']), 'email_source' => $lead->email_source?->value, 'email_source_label' => $lead->email_source?->label(), 'email_source_at' => $lead->email_source_at?->toISOString(), 'email_source_by' => $lead->emailSourceUser?->name, 'extra' => $lead->extra ?? [], 'admitted' => $lead->check_override ? Arr::only($lead->check_override, ['reason', 'name', 'at']) : null, 'may_name' => app(PastClientService::class)->matches($lead),
            // The next email is a first one or a follow-up, and a person has to approve it.
            'needs_review' => $this->leads->isCold($lead) && $this->outreach->settings($lead->workspace)['review'],
            'messages' => $lead->messages->map(fn ($message) => ['id' => $message->id, 'direction' => $message->direction, 'channel' => $message->channel, 'body' => $message->body, 'delivery' => $message->delivery, 'by' => $message->creator?->name, 'at' => $message->created_at?->toISOString(), 'files' => MessageFileService::present($message->files->concat($message->inbox_message_id ? $message->inboxFiles : []), $this->workspace())]),
            'sends' => $lead->sends->map(fn ($send) => ['id' => $send->id, 'step' => $send->step, 'subject' => $send->subject, 'body' => $send->status === 'draft' ? $send->body : null, 'automatic' => $send->automatic, 'status' => $send->result(), 'failure' => $send->failure, 'scheduled_at' => $send->scheduled_at?->toISOString(), 'approved_by' => $send->approval?->approver_name, 'approved_at' => $send->approval?->approved_at?->toISOString()]),
            'proposal' => $proposal ? ['stage' => $proposal->stage->value, 'stage_label' => $proposal->stage->label(), 'note' => $proposal->stage_note, 'review' => $proposal->website_review, 'figures' => $proposal->semrush_snapshot, 'content' => $proposal->content, 'is_public' => $proposal->is_public, 'views' => $proposal->views, 'last_viewed_at' => $proposal->last_viewed_at?->toISOString(), 'url' => route('proposal.show', $proposal->slug)] : null,
            'client' => $lead->client ? ['name' => $lead->client->name, 'slug' => $user->can('view', $lead->client) ? $lead->client->slug : null] : null,
        ];
    }
}
