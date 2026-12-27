<?php

namespace App\Http\Controllers\Api\Features;

use App\Enums\AccessStatus;
use App\Enums\BillingModel;
use App\Enums\Currency;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\LeadMessage;
use App\Models\SalesType;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Clients\ClientFiguresService;
use App\Services\Clients\ClientOutreachService;
use App\Services\Clients\ClientProfileService;
use App\Services\Clients\ClientService;
use App\Services\Clients\DocumentDraftService;
use App\Services\Clients\ImmersionService;
use App\Services\Clients\Strategy\StrategyWriter;
use App\Services\Delivery\ContentGenerator;
use App\Services\Documents\DocumentService;
use App\Services\Messaging\MessageFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClientProfileController extends FeatureController
{
    public function __construct(private ClientProfileService $profiles, private DocumentDraftService $drafts) {}

    public function show(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data($this->profiles->show($this->openClient($client), $request->user()));
    }

    /** The conversation from before they were a client. */
    public function history(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data($this->profiles->history($this->openClient($client), $request->user())->map(fn (LeadMessage $message) => [
            'id' => $message->id, 'direction' => $message->direction, 'body' => $message->body, 'delivery' => $message->delivery, 'by' => $message->creator?->name, 'at' => $message->created_at?->toISOString(),
            'files' => MessageFileService::present($message->files, $this->workspace()),
        ]));
    }

    /** Choices for the client form. */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $space = $this->workspace();
        abort_unless($user->hasPermission('workspace.clients.view', $space), 403);
        $manages = $user->roleInWorkspace($space)->canManageWorkspace();
        $people = fn (UserRole $role) => ! $manages ? [] : User::query()->where('is_active', true)->whereHas('memberships', fn ($m) => $m->where('workspace_id', $space->id)->where('is_active', true)->where('role', $role))->orderBy('name')->get(['id', 'name'])->map(fn ($person) => ['value' => $person->id, 'label' => $person->name]);

        return $this->data([
            'team_leaders' => $people(UserRole::TeamLeader), 'writers' => $people(UserRole::Writer), 'can_assign' => $manages,
            'sales_types' => SalesType::query()->whereBelongsTo($space)->orderBy('name')->get(['id', 'name'])->map(fn ($type) => ['value' => $type->id, 'label' => $type->name]),
            'delivery_methods' => array_map(fn ($method) => ['value' => $method, 'label' => $method], ClientService::DELIVERY_METHODS),
            'billing_models' => BillingModel::options(), 'currencies' => Currency::options(), 'access_statuses' => AccessStatus::options(), 'access_services' => ClientProfileService::ACCESS_SERVICES,
        ]);
    }

    public function saveBackground(Request $request, string $workspace, int $client): JsonResponse
    {
        $this->profiles->saveBackground($this->openClient($client), $request->user(), $request->validate(array_fill_keys(array_keys(ClientProfileService::BACKGROUND), ['nullable', 'string', 'max:5000'])));

        return $this->show($request, $workspace, $client);
    }

    public function saveQuestionnaire(Request $request, string $workspace, int $client, ImmersionService $immersion): JsonResponse
    {
        $immersion->save($this->openClient($client), $request->user(), $request->validate(ImmersionService::rules()));

        return $this->show($request, $workspace, $client);
    }

    /** The answers as a Word document of the client. */
    public function questionnaireDocument(Request $request, string $workspace, int $client, ImmersionService $immersion): JsonResponse
    {
        return $this->data($immersion->document($this->openClient($client), $request->user())->only(['id', 'title']), 201);
    }

    public function saveContact(Request $request, string $workspace, int $client, ?int $contact = null): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:40'], 'role' => ['nullable', 'string', 'max:120']]);
        $this->profiles->saveContact($this->openClient($client), $request->user(), $data, $contact);

        return $this->show($request, $workspace, $client);
    }

    public function deleteContact(Request $request, string $workspace, int $client, int $contact): JsonResponse
    {
        $this->profiles->deleteContact($this->openClient($client), $request->user(), $contact);

        return $this->show($request, $workspace, $client);
    }

    public function saveTerms(Request $request, string $workspace, int $client): JsonResponse
    {
        $money = ['nullable', 'numeric', 'min:0', 'max:9999999'];
        $this->profiles->saveTerms($this->openClient($client), $request->user(), $request->validate([
            'billing_model' => ['required', Rule::enum(BillingModel::class)], 'currency' => ['required', Rule::enum(Currency::class)], 'retainer_fee' => $money, 'piece_price' => $money, 'word_price' => $money, 'enquiry_value' => $money, 'margin_percent' => ['nullable', 'numeric', 'between:0,100'],
        ]));

        return $this->show($request, $workspace, $client);
    }

    public function saveTypePrice(Request $request, string $workspace, int $client, string $type): JsonResponse
    {
        $money = ['nullable', 'numeric', 'gt:0', 'max:9999999'];
        $price = $request->validate(['piece_price' => [...$money, 'required_without:word_price'], 'word_price' => $money]);
        $this->profiles->saveTypePrice($this->openClient($client), $request->user(), $type, ['piece_price' => $price['piece_price'] ?? null, 'word_price' => $price['word_price'] ?? null]);

        return $this->show($request, $workspace, $client);
    }

    public function deleteTypePrice(Request $request, string $workspace, int $client, string $type): JsonResponse
    {
        $this->profiles->saveTypePrice($this->openClient($client), $request->user(), $type, null);

        return $this->show($request, $workspace, $client);
    }

    public function satisfaction(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->data($this->profiles->satisfaction($this->openClient($client), $request->user()));
    }

    public function saveAccess(Request $request, string $workspace, int $client, ?int $access = null): JsonResponse
    {
        $this->profiles->saveAccess($this->openClient($client), $request->user(), $request->validate(['account_id' => ['nullable', 'string', 'max:120'], 'service' => ['required', 'string', 'max:80'], 'status' => ['required', Rule::enum(AccessStatus::class)], 'login' => ['nullable', 'string', 'max:255'], 'secret' => ['nullable', 'string', 'max:2000'], 'notes' => ['nullable', 'string', 'max:2000']]), $access);

        return $this->show($request, $workspace, $client);
    }

    public function revealAccess(Request $request, string $workspace, int $client, int $access): JsonResponse
    {
        return $this->data($this->profiles->revealAccess($this->openClient($client), $request->user(), $access))->header('Cache-Control', 'no-store, private');
    }

    public function deleteAccess(Request $request, string $workspace, int $client, int $access): JsonResponse
    {
        $this->profiles->deleteAccess($this->openClient($client), $request->user(), $access);

        return $this->show($request, $workspace, $client);
    }

    public function checklist(Request $request, string $workspace, int $client): JsonResponse
    {
        return $this->list($request, $this->openClient($client));
    }

    private function list(Request $request, Client $client): JsonResponse
    {
        $user = $request->user();
        // The strategy is written in the background, so it is still here when somebody comes back.
        $written = app(StrategyWriter::class)->latest($client);
        $mine = $written && ($written->user_id === $user->id || $user->hasPermission('delivery.workflow.manage', $client->workspace_id)) && $user->can('create', [ClientDocument::class, $client]);

        return response()->json(['strategy' => $mine ? app(ContentGenerator::class)->show($written) : null, 'data' => $this->profiles->checklist($client, $user), 'prompts' => $this->drafts->prompts(), 'can' => [
            'draft' => app(AiService::class)->isAvailable() && $user->can('create', [ClientDocument::class, $client]), 'approve' => (bool) $user->roleInWorkspace($client->workspace_id)?->canManageWorkspace(),
        ]]);
    }

    /** Which prompt writes this kind of document. */
    public function updateDocumentType(Request $request, string $workspace, int $client, int $type): JsonResponse
    {
        $found = $this->openClient($client);
        $data = $request->validate(['prompt' => ['required', Rule::in(DocumentDraftService::PROMPTS)], 'instructions' => ['nullable', 'string', 'max:5000']]);
        $this->drafts->choosePrompt($this->documentType($type), $request->user(), $data['prompt'], $data['instructions'] ?? null);

        return $this->list($request, $found);
    }

    /** A text to check, or the work in the background that writes it. No document is saved. */
    public function draftDocument(Request $request, string $workspace, int $client, int $type): JsonResponse
    {
        return $this->data($this->drafts->draft($this->openClient($client), $request->user(), $this->documentType($type)));
    }

    public function saveDraftedDocument(Request $request, string $workspace, int $client, int $type): JsonResponse
    {
        $found = $this->openClient($client);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'text' => ['required', 'string', 'max:400000']]);
        $this->drafts->save($found, $request->user(), $this->documentType($type), $data['title'], $data['text']);

        return $this->list($request, $found);
    }

    private function documentType(int $id): DocumentType
    {
        return DocumentType::query()->whereBelongsTo($this->workspace())->with('prompt')->findOrFail($id);
    }

    public function addDocumentType(Request $request, string $workspace, int $client): JsonResponse
    {
        $found = $this->openClient($client);
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'method' => ['nullable', 'string', 'max:120']]);
        $this->profiles->addDocumentType($this->workspace(), $request->user(), $data['name'], $data['method'] ?? null);

        return $this->list($request, $found);
    }

    public function verifyDocumentType(Request $request, string $workspace, int $client, int $type): JsonResponse
    {
        $found = $this->openClient($client);
        $this->profiles->verifyDocumentType($this->workspace(), $request->user(), $type);

        return $this->list($request, $found);
    }

    public function figures(Request $request, ClientFiguresService $figures): JsonResponse
    {
        return $this->data($figures->show($this->workspace(), $request->user()));
    }

    public function followUp(Request $request, string $workspace, int $client, ClientOutreachService $outreach): JsonResponse
    {
        return $this->data(['id' => $outreach->followUp($this->openClient($client), $request->user())->id]);
    }

    public function proposal(Request $request, string $workspace, int $client, ClientOutreachService $outreach): JsonResponse
    {
        return $this->data(['lead_id' => $outreach->proposal($this->openClient($client), $request->user())->lead_id]);
    }

    public function chaseAccess(Request $request, string $workspace, int $client, int $access, ClientOutreachService $outreach): JsonResponse
    {
        return $this->data(['id' => $outreach->chaseAccess($this->openClient($client), $request->user(), $access)->id]);
    }

    /** Sets what a document is and whether the client may see it. */
    public function classifyDocument(Request $request, string $workspace, int $client, int $document, DocumentService $documents): JsonResponse
    {
        $found = $this->openClient($client);
        $row = $found->documents()->findOrFail($document);
        $this->authorize('update', $row);
        $data = $request->validate(['document_type_id' => ['sometimes', 'nullable', 'integer'], 'visible_to_client' => ['sometimes', 'boolean']]);
        abort_if(! empty($data['document_type_id']) && ! DocumentType::query()->whereBelongsTo($this->workspace())->whereKey($data['document_type_id'])->exists(), 422, 'Choose a document type of this workspace.');
        $row = $documents->classify($row, $request->user(), $data);

        return $this->data([...$row->only(['id', 'document_type_id', 'visible_to_client']), 'release_waiting' => ! $row->visible_to_client && ($data['visible_to_client'] ?? false)]);
    }
}
