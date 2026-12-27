<?php

namespace App\Services\Clients;

use App\Enums\ActivityEvent;
use App\Enums\BillingModel;
use App\Models\Client;
use App\Models\ClientAccessDetail;
use App\Models\ClientCommercial;
use App\Models\ClientContact;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Content\ContentTypeService;
use App\Services\Messaging\MessageFileService;
use App\Services\Platform\PortalDefaults;
use App\Services\Reporting\SatisfactionService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Contacts, commercial terms, writer offers, access details and the document checklist. */
class ClientProfileService
{
    public const DOCUMENT_TYPES = [
        'Brand guidelines' => 'Generate from website', 'Tone of voice' => 'Generate from website', 'Content immersion document' => 'Template and client call',
        'Personas' => 'Generate from GA4 and website', 'Competitor list' => 'Generate from Semrush', 'Content strategy' => 'Generate from keyword database',
        'Technical SEO audit' => 'Generate from Semrush site audit', 'Keyword report' => 'Generate from Semrush and Search Console', 'Style guide' => 'Bough default, client edits', 'FAQ bank' => 'Generate from Search Console questions',
    ];

    /** Internal notes about a client. Never part of anything a client reads. The business and its markets are in the questionnaire (ImmersionService). */
    public const BACKGROUND = ['challenges' => 'Key challenges', 'priorities' => 'Current priorities', 'history' => 'Important past issues', 'operations' => 'Working notes', 'team' => 'People at the client'];

    /** Services offered when somebody adds access details. Any other name can be typed. */
    public const ACCESS_SERVICES = ['Google Ads', 'Meta Ads', 'LinkedIn Ads', 'HubSpot CRM', 'Other CRM', 'Email marketing', 'Google Analytics', 'Google Search Console', 'WordPress'];

    public function __construct(private ActivityLogger $activity, private MessageFileService $files, private ContentTypeService $types, private SatisfactionService $satisfaction) {}

    public function show(Client $client, User $user): array
    {
        abort_unless($user->can('view', $client), 403);
        $workspace = $client->workspace_id;
        // Read here to work out the offer; prices are returned only with their own permission.
        $terms = DatabaseContext::forWorkspace($workspace, fn () => $client->commercial);

        return [
            // Client contacts are for the people who run the account, not for writers and VAs.
            'contacts' => $user->hasPermission('delivery.workflow.manage', $workspace) || $user->can('update', $client) ? $client->contacts()->orderBy('id')->get(['id', 'name', 'email', 'phone', 'role']) : null,
            'questionnaire' => $this->mayReadHistory($client, $user) ? app(ImmersionService::class)->show($client) : null,
            'background' => $this->mayReadHistory($client, $user) ? array_map(fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'text' => $client->background[$key] ?? null], array_keys(self::BACKGROUND), self::BACKGROUND) : null,
            'commercial' => $user->hasPermission('commercial.terms.view', $workspace) ? $terms?->only(['billing_model', 'currency', 'retainer_fee', 'piece_price', 'word_price', 'margin_percent', 'enquiry_value']) : null,
            'standard_margin' => $user->hasPermission('commercial.terms.update', $workspace) ? PortalDefaults::get('margin_percent') : null,
            'type_prices' => $user->hasPermission('commercial.terms.view', $workspace) ? array_map(fn (string $type, array $price) => ['type' => $type, 'label' => $this->types->label($workspace, $type), ...$price], array_keys($terms->type_prices ?? []), $terms->type_prices ?? []) : null,
            'offer' => $user->hasPermission('commercial.offers.view', $workspace) ? $this->offer($client, $terms) : null,
            'access' => $user->hasPermission('commercial.access.view', $workspace) ? $client->accessDetails()->orderBy('service')->get()->map(fn (ClientAccessDetail $row) => [
                'id' => $row->id, 'service' => $row->service, 'account_id' => $row->account_id, 'status' => $row->status->value, 'notes' => $row->notes, 'has_login' => filled($row->login) || filled($row->secret),
            ]) : null,
            'can' => [
                'update' => $user->can('update', $client), 'background' => $this->mayReadHistory($client, $user), 'history' => isset($client->metadata['lead_id']) && $this->mayReadHistory($client, $user), 'terms_view' => $user->hasPermission('commercial.terms.view', $workspace), 'terms_update' => $user->hasPermission('commercial.terms.update', $workspace),
                'access_view' => $user->hasPermission('commercial.access.view', $workspace), 'access_update' => $user->hasPermission('commercial.access.update', $workspace), 'access_chase' => $user->hasPermission('inbox.outbox.create', $workspace), 'access_reveal' => $user->hasPermission('commercial.access.reveal', $workspace),
            ],
        ];
    }

    /** The conversation from before they were a client, for the people who run the account. */
    public function history(Client $client, User $user): Collection
    {
        abort_unless($user->can('view', $client) && $this->mayReadHistory($client, $user), 403);

        return $this->files->history($client);
    }

    private function mayReadHistory(Client $client, User $user): bool
    {
        return self::runsAccount($client, $user);
    }

    /** An Admin, or the people who manage the work of this client. */
    public static function runsAccount(Client $client, User $user): bool
    {
        return $user->hasPermission('delivery.workflow.manage', $client->workspace_id) || $user->can('update', $client);
    }

    /** Background and priorities. The people who run the account keep these up to date. */
    public function saveBackground(Client $client, User $user, array $data): void
    {
        abort_unless($user->can('view', $client) && $this->mayReadHistory($client, $user), 403);
        DB::transaction(function () use ($client, $data): void {
            $locked = Client::query()->lockForUpdate()->findOrFail($client->id);
            $locked->update(['background' => array_filter([...$locked->background ?? [], ...Arr::only($data, array_keys(self::BACKGROUND))], filled(...)) ?: null]);
        });
        $client->refresh();
        $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['background']]);
    }

    public function saveContact(Client $client, User $user, array $data, ?int $id = null): ClientContact
    {
        abort_unless($user->can('update', $client), 403);
        $contact = $id ? $client->contacts()->findOrFail($id) : $client->contacts()->make();
        $contact->fill(Arr::only($data, ['name', 'email', 'phone', 'role']))->save();
        $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['contacts']]);

        return $contact;
    }

    public function deleteContact(Client $client, User $user, int $id): void
    {
        abort_unless($user->can('update', $client), 403);
        $client->contacts()->findOrFail($id)->delete();
        $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['contacts']]);
    }

    public function saveTerms(Client $client, User $user, array $data): ClientCommercial
    {
        abort_unless($user->hasPermission('commercial.terms.update', $client->workspace_id) && $user->can('view', $client), 403);

        return DB::transaction(function () use ($client, $user, $data) {
            // The default margin applies when terms are first recorded; it never replaces a saved one.
            $terms = ClientCommercial::query()->firstOrNew(['client_id' => $client->id], ['workspace_id' => $client->workspace_id, 'margin_percent' => PortalDefaults::get('margin_percent'), 'created_by' => $user->id]);
            $terms->fill(array_filter(Arr::only($data, ['billing_model', 'currency', 'retainer_fee', 'piece_price', 'word_price', 'margin_percent', 'enquiry_value']), fn ($value, $key) => $value !== null || $key !== 'margin_percent', ARRAY_FILTER_USE_BOTH));
            $fields = array_keys($terms->getDirty());
            $terms->save();
            // Names of the fields only: activity is visible to more people than prices are.
            $this->activity->log(ActivityEvent::ClientCommercialsUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => $fields]);

            return $terms;
        });
    }

    /** A price for one type of content. It replaces the general piece and word price for that type; null removes it. */
    public function saveTypePrice(Client $client, User $user, string $type, ?array $price): void
    {
        abort_unless($user->hasPermission('commercial.terms.update', $client->workspace_id) && $user->can('view', $client), 403);
        DB::transaction(function () use ($client, $user, $type, $price) {
            $terms = ClientCommercial::query()->where('client_id', $client->id)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['content_type' => 'Save the commercial terms of this client first.']);
            $prices = $terms->type_prices ?? [];
            if ($price && ! isset($prices[$type]) && ! in_array($type, $this->types->keys($client->workspace_id), true)) {
                throw ValidationException::withMessages(['content_type' => 'Choose a content type of this workspace.']);
            }
            $prices[$type] = $price;
            $terms->update(['type_prices' => array_filter($prices) ?: null]);
            $this->activity->log(ActivityEvent::ClientCommercialsUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['type_prices']]);
        });
    }

    /** Satisfaction and what it is made of, for the people who may see scores. */
    public function satisfaction(Client $client, User $user): array
    {
        abort_unless($user->hasPermission('reporting.satisfaction.view', $client->workspace_id) && $user->can('view', $client), 403);

        return $this->satisfaction->score($client);
    }

    /** What a Team Leader may offer. The price and margin it comes from are never included. */
    public function offer(Client $client, ?ClientCommercial $terms): ?array
    {
        if (! $terms) {
            return null;
        }
        $keep = 1 - (float) $terms->margin_percent / 100;
        $word = $terms->word_price !== null ? (float) $terms->word_price
            : ($terms->billing_model === BillingModel::Retainer && $terms->retainer_fee && $client->monthly_word_allowance ? (float) $terms->retainer_fee / $client->monthly_word_allowance : null);

        $offer = fn (?float $word, ?float $piece) => ['per_word' => $word !== null ? round($word * $keep, 4) : null, 'per_piece' => $piece !== null ? round($piece * $keep, 2) : null];

        return [
            'currency' => $terms->currency->value, ...$offer($word, $terms->piece_price !== null ? (float) $terms->piece_price : null),
            'types' => array_map(fn (string $type) => ['type' => $type, 'label' => $this->types->label($client->workspace_id, $type), ...$offer($terms->priceFor($type)['word'], $terms->priceFor($type)['piece'])], array_keys($terms->type_prices ?? [])),
        ];
    }

    public function saveAccess(Client $client, User $user, array $data, ?int $id = null): ClientAccessDetail
    {
        abort_unless($user->hasPermission('commercial.access.update', $client->workspace_id) && $user->can('view', $client), 403);
        $row = $id ? $client->accessDetails()->findOrFail($id) : $client->accessDetails()->make(['workspace_id' => $client->workspace_id, 'created_by' => $user->id]);
        $row->fill(Arr::only($data, ['service', 'account_id', 'status', 'notes']));
        // Blank keeps the stored login, because it is never sent to the browser to be sent back.
        foreach (['login', 'secret'] as $field) {
            if (filled($data[$field] ?? null)) {
                $row->$field = $data[$field];
            }
        }
        $row->save();
        $this->activity->log(ActivityEvent::ClientAccessUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'service' => $row->service, 'status' => $row->status->value]);

        return $row;
    }

    public function revealAccess(Client $client, User $user, int $id): array
    {
        abort_unless($user->hasPermission('commercial.access.reveal', $client->workspace_id) && $user->can('view', $client), 403);
        $row = $client->accessDetails()->findOrFail($id);
        $this->activity->log(ActivityEvent::ClientAccessRevealed, $client->workspace, $user, $client, ['name' => $client->name, 'service' => $row->service]);

        return ['login' => $row->login, 'secret' => $row->secret];
    }

    public function deleteAccess(Client $client, User $user, int $id): void
    {
        abort_unless($user->hasPermission('commercial.access.update', $client->workspace_id) && $user->can('view', $client), 403);
        $row = $client->accessDetails()->findOrFail($id);
        $this->activity->log(ActivityEvent::ClientAccessUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'service' => $row->service, 'status' => 'removed']);
        $row->delete();
    }

    /** New kinds of document count as unchecked until an Admin approves them. */
    public function addDocumentType(Workspace $workspace, User $user, string $name, ?string $method): void
    {
        abort_unless($user->hasPermission('operations.documents.upload', $workspace) || $user->hasPermission('operations.documents.link', $workspace), 403);
        $type = DocumentType::query()->createOrFirst(['workspace_id' => $workspace->id, 'name' => $name], ['method' => $method, 'created_by' => $user->id]);
        if (! $type->wasRecentlyCreated) {
            throw ValidationException::withMessages(['name' => 'There is already a document type with this name.']);
        }
    }

    public function verifyDocumentType(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->roleInWorkspace($workspace)?->canManageWorkspace(), 403);
        DocumentType::query()->whereBelongsTo($workspace)->findOrFail($id)->update(['verified_at' => now(), 'verified_by' => $user->id]);
    }

    /** What we need for a client, and which documents already cover it. */
    public function checklist(Client $client, User $user): array
    {
        abort_unless($user->can('view', $client) && $user->hasPermission('operations.documents.view', $client->workspace_id), 403);
        if (! DocumentType::query()->where('workspace_id', $client->workspace_id)->exists()) {
            DocumentType::query()->insertOrIgnore(array_map(fn ($name, $method) => ['workspace_id' => $client->workspace_id, 'name' => $name, 'method' => $method, 'created_at' => now(), 'updated_at' => now()], array_keys(self::DOCUMENT_TYPES), self::DOCUMENT_TYPES));
        }
        $manages = (bool) $user->roleInWorkspace($client->workspace_id)?->canManageWorkspace();
        $documents = $client->documents()->whereNotNull('document_type_id')->get(['id', 'title', 'document_type_id'])->groupBy('document_type_id');

        return DocumentType::query()->where('workspace_id', $client->workspace_id)->with('prompt:id,key')->orderBy('name')->get()->map(fn (DocumentType $type) => [
            'id' => $type->id, 'name' => $type->name, 'method' => $type->method, 'prompt' => DocumentDraftService::promptKey($type), ...$manages ? ['instructions' => $type->instructions] : [], 'verified' => $type->verified_at !== null, 'from_answers' => $type->name === ImmersionService::DOCUMENT,
            'documents' => ($documents[$type->id] ?? collect())->map->only(['id', 'title'])->values(),
        ])->all();
    }
}
