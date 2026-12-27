<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/** The addresses and domains no sales email goes to: unsubscribed, came back, or added by a person with a reason. */
class BlockedAddressService
{
    public const MANUAL = 'blocked';

    public function __construct(private ActivityLogger $activity) {}

    public function list(Workspace $workspace, User $user, array $filters): LengthAwarePaginator
    {
        abort_unless($user->hasPermission('sales.schedule.view', $workspace), 403);

        return Pagination::paginate(EmailSuppression::query()->whereBelongsTo($workspace)->when(trim((string) ($filters['search'] ?? '')), fn ($q, $search) => $q->whereLike('email', "%$search%"))->latest('id'), $filters);
    }

    /** One address, or a whole domain as "example.com" or "@example.com". */
    public function block(Workspace $workspace, User $user, string $address, string $note): void
    {
        abort_unless($user->hasPermission('sales.schedule.update', $workspace), 403);
        $address = mb_strtolower(trim($address));
        if (! str_contains($address, '@')) {
            $address = "@$address";
        }
        if (! filter_var(str_starts_with($address, '@') ? "a$address" : $address, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['address' => 'Enter an email address or a domain, such as example.com.']);
        }
        if (EmailSuppression::query()->whereBelongsTo($workspace)->where('email', $address)->exists()) {
            throw ValidationException::withMessages(['address' => 'This address is already blocked.']);
        }
        CommercialEmail::suppress($workspace->id, $address, self::MANUAL, $note);
        $this->activity->log(ActivityEvent::AddressBlocked, $workspace, $user, null, ['name' => $address]);
    }

    /** Someone who unsubscribed stays unsubscribed: that is their decision and the law. */
    public function unblock(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('sales.leads.delete', $workspace), 403);
        $row = EmailSuppression::query()->whereBelongsTo($workspace)->findOrFail($id);
        if ($row->reason === CommercialEmail::UNSUBSCRIBED) {
            throw ValidationException::withMessages(['address' => 'This person unsubscribed. The address stays blocked.']);
        }
        $row->delete();
        $this->activity->log(ActivityEvent::AddressUnblocked, $workspace, $user, null, ['name' => $row->email]);
    }
}
