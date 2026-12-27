<?php

namespace App\Http\Controllers\Api\Features;

use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Services\Sales\BlockedAddressService;
use App\Services\Sales\EmailTemplateService;
use App\Services\Sales\EmailText;
use App\Services\Sales\LeadImportService;
use App\Services\Sales\LeadService;
use App\Services\Sales\PastClientService;
use App\Services\Sales\SalesResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Texts, blocked addresses, results and clients we may name. The services check the permissions. */
class OutreachController extends FeatureController
{
    public function __construct(private EmailTemplateService $templates, private BlockedAddressService $blocked, private SalesResultService $results, private PastClientService $clients) {}

    public function templates(Request $request): JsonResponse
    {
        return $this->data(['templates' => $this->templates->list($this->workspace(), $request->user()), 'variables' => EmailText::VARIABLES]);
    }

    public function saveTemplate(Request $request, string $workspace, ?int $template = null): JsonResponse
    {
        abort_unless($request->user()->hasPermission('sales.schedule.update', $this->workspace()), 403);
        $this->templates->save($this->workspace(), $request->user(), $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('email_templates')->where('workspace_id', $this->workspace()->id)->ignore($template)], ...$this->text(),
        ]), $template);

        return $this->templates($request);
    }

    public function deleteTemplate(Request $request, string $workspace, int $template): JsonResponse
    {
        $this->templates->delete($this->workspace(), $request->user(), $template);

        return $this->templates($request);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([...$this->text(), 'lead_id' => ['nullable', 'integer']]);

        return $this->data($this->templates->preview($this->workspace(), $request->user(), $data['subject'], $data['body'], $this->lead($request, $data)));
    }

    public function test(Request $request): JsonResponse
    {
        $data = $request->validate([...$this->text(), 'lead_id' => ['nullable', 'integer']]);
        $delivery = $this->templates->sendTest($this->workspace(), $request->user(), $data['subject'], $data['body'], $this->lead($request, $data));

        return $this->data(['delivery' => $delivery, 'to' => $request->user()->email]);
    }

    public function check(Request $request, LeadService $leads, string $workspace, int $lead): JsonResponse
    {
        $data = $request->validate(['subject' => ['nullable', 'string', 'max:200'], 'body' => ['required', 'string', 'max:20000']]);

        return $this->data($this->templates->check($leads->find($this->workspace(), $request->user(), $lead), $request->user(), (string) ($data['subject'] ?? ''), $data['body']));
    }

    public function blocked(Request $request): JsonResponse
    {
        return $this->page($this->blocked->list($this->workspace(), $request->user(), $request->query()), fn (EmailSuppression $row) => [
            'id' => $row->id, 'address' => $row->email, 'reason' => $row->reason, 'note' => $row->note, 'since' => $row->created_at?->toISOString(), 'removable' => $row->reason !== 'unsubscribed' && $request->user()->hasPermission('sales.leads.delete', $row->workspace_id),
        ]);
    }

    public function block(Request $request): JsonResponse
    {
        $data = $request->validate(['address' => ['required', 'string', 'max:255'], 'note' => ['required', 'string', 'max:300']]);
        $this->blocked->block($this->workspace(), $request->user(), $data['address'], $data['note']);

        return $this->data(null, 201);
    }

    public function unblock(Request $request, string $workspace, int $address): JsonResponse
    {
        $this->blocked->unblock($this->workspace(), $request->user(), $address);

        return $this->data(null);
    }

    public function results(Request $request): JsonResponse|Response
    {
        $data = $request->validate(['days' => ['sometimes', 'integer', 'in:30,90,365'], 'format' => ['sometimes', 'in:csv,xlsx']]);
        $days = (int) ($data['days'] ?? 90);

        return isset($data['format'])
            ? $this->results->resultsFile($this->workspace(), $request->user(), $days)->download("sales results $days days", $data['format'])
            : $this->data($this->results->results($this->workspace(), $request->user(), $days));
    }

    public function export(Request $request): Response
    {
        $format = $request->validate(['format' => ['required', 'in:csv,xlsx']])['format'];

        return $this->results->leadsFile($this->workspace(), $request->user(), $request->query())->download('leads', $format);
    }

    public function clients(Request $request): JsonResponse
    {
        return $this->data($this->clients->list($this->workspace(), $request->user()));
    }

    public function markClient(Request $request, string $workspace, int $named): JsonResponse
    {
        $this->clients->mark($this->workspace(), $request->user(), $named, $request->validate(['may_be_named' => ['required', 'boolean']])['may_be_named']);

        return $this->clients($request);
    }

    public function deleteImportProfile(Request $request, LeadImportService $imports, string $workspace, int $profile): JsonResponse
    {
        $imports->deleteProfile($this->workspace(), $request->user(), $profile);

        return $this->data(null);
    }

    private function text(): array
    {
        return ['subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:10000']];
    }

    private function lead(Request $request, array $data): ?Lead
    {
        return empty($data['lead_id']) ? null : app(LeadService::class)->find($this->workspace(), $request->user(), (int) $data['lead_id']);
    }
}
