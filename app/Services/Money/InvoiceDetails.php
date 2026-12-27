<?php

namespace App\Services\Money;

use App\Enums\ActivityEvent;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Platform\PortalSender;
use Illuminate\Support\Arr;

/** What an invoice says about the business that sends it. Nothing is filled in by itself except the name and address of the sender. */
class InvoiceDetails
{
    public const FIELDS = ['business_name', 'business_number', 'address', 'bank_details', 'payment_note'];

    public function __construct(private ActivityLogger $activity) {}

    /** @return array<string, ?string> */
    public function for(Workspace $workspace): array
    {
        $saved = InvoiceSetting::query()->whereBelongsTo($workspace)->first()?->only(self::FIELDS) ?? array_fill_keys(self::FIELDS, null);

        return [...$saved, 'business_name' => $saved['business_name'] ?: PortalSender::name(), 'address' => $saved['address'] ?: PortalSender::address()];
    }

    /** An issued invoice keeps the details it was issued with. */
    public function of(Invoice $invoice): array
    {
        return $invoice->issuer ?? $this->for($invoice->workspace);
    }

    public function show(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('money.invoices.view', $workspace), 403);

        return [...$this->for($workspace), 'can_change' => $this->canChange($workspace, $user)];
    }

    /** Bank details decide where money goes, so changing them needs the same permission as approving payments. */
    public function save(Workspace $workspace, User $user, array $data): array
    {
        abort_unless($this->canChange($workspace, $user), 403);
        $settings = InvoiceSetting::query()->firstOrNew(['workspace_id' => $workspace->id]);
        $settings->fill([...Arr::only($data, self::FIELDS), 'updated_by' => $user->id]);
        $changed = array_values(array_intersect(self::FIELDS, array_keys($settings->getDirty())));
        $settings->save();
        // Which fields changed, never what they say.
        $this->activity->log(ActivityEvent::InvoiceDetailsUpdated, $workspace, $user, null, ['fields' => $changed]);

        return $this->show($workspace, $user);
    }

    private function canChange(Workspace $workspace, User $user): bool
    {
        return $user->hasPermission('money.payments.approve', $workspace);
    }
}
