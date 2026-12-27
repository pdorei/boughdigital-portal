<?php

namespace App\Services\Money;

use App\Enums\ActivityEvent;
use App\Enums\ArticleStage;
use App\Enums\WriterInvoiceStatus;
use App\Models\Article;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterInvoice;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Notifications\PortalNotifier;
use App\Services\People\WriterService;
use App\Services\Platform\PortalDefaults;
use App\Services\Workspaces\WorkspaceStorageService;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pay is calculated from pieces the client approved in the month, capped at
 * the brief's word target. A writer's invoice is compared with it; a
 * difference is never approved without a note. No payment is made here.
 */
class WriterPayService
{
    private const TOLERANCE = 1.00;

    public function __construct(private WriterService $writers, private ActivityLogger $activity, private PortalNotifier $notifier, private DateTimePreferenceService $dates, private WorkspaceStorageService $storage) {}

    public function calculate(Workspace $workspace, User $writer, CarbonImmutable $month): array
    {
        // Work stays payable after the writer loses access to the client.
        return DatabaseContext::forWorkspace($workspace, function () use ($workspace, $writer, $month) {
            $timezone = $this->dates->workspaceBusinessPreferences($workspace)['timezone'];
            $start = CarbonImmutable::parse($month->format('Y-m-01'), $timezone);
            $pieces = Article::query()->whereBelongsTo($workspace)->where('assigned_writer_id', $writer->id)->whereIn('stage', ArticleStage::done())
                ->where('client_approved_at', '>=', $start->utc())->where('client_approved_at', '<', $start->addMonth()->utc())->with('client:id,name')->orderBy('client_approved_at')->get();
            $lines = $pieces->map(fn (Article $piece) => [
                'title' => $piece->title, 'client' => $piece->client->name, 'words' => (int) $piece->word_count, 'target' => $piece->word_target, 'billable' => $piece->billableWords(),
                'capped' => $piece->word_target !== null && $piece->word_count > $piece->word_target, 'rate' => $piece->writer_rate, 'rate_type' => $piece->writer_rate_type,
                'amount' => $piece->writer_rate === null ? null : WriterService::amount($piece),
            ])->all();

            return ['month' => $start->format('Y-m'), 'lines' => $lines, 'total' => round(array_sum(array_column($lines, 'amount')), 2), 'missing_rates' => count(array_filter($lines, fn ($line) => $line['amount'] === null))];

        });
    }

    public function own(Workspace $workspace, User $user, CarbonImmutable $month): array
    {
        abort_unless($user->hasPermission('money.own_pay.view', $workspace), 403);

        return [...$this->calculate($workspace, $user, $month), 'invoice' => $this->present(WriterInvoice::query()->whereBelongsTo($workspace)->where('user_id', $user->id)->whereDate('month', $month->startOfMonth())->with('events')->first())];
    }

    public function upload(Workspace $workspace, User $user, CarbonImmutable $month, float $amount, UploadedFile $file): WriterInvoice
    {
        abort_unless($user->hasPermission('money.own_pay.submit', $workspace), 403);
        $month = $month->startOfMonth();
        $current = WriterInvoice::query()->whereBelongsTo($workspace)->where('user_id', $user->id)->whereDate('month', $month)->first();
        $this->ensureOpen($current);
        $calculated = $this->calculate($workspace, $user, $month);
        $disk = $this->storage->privateDisk();
        $path = "workspaces/$workspace->id/writer-invoices/$user->id/".Str::uuid().'.'.($file->guessExtension() ?: 'bin');
        if (! $this->storage->disk($disk)->put($path, $file->get())) {
            throw ValidationException::withMessages(['file' => 'The file could not be stored. Try again.']);
        }

        try {
            $old = null;
            $invoice = DB::transaction(function () use ($workspace, $user, $month, $amount, $file, $calculated, $disk, $path, &$old) {
                $invoice = WriterInvoice::query()->whereBelongsTo($workspace)->where('user_id', $user->id)->whereDate('month', $month)->lockForUpdate()->first() ?? new WriterInvoice(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'month' => $month->toDateString()]);
                $this->ensureOpen($invoice);
                $old = $invoice->exists ? [$invoice->storage_disk, $invoice->storage_path] : null;
                $invoice->fill([
                    'calculated_amount' => $calculated['total'], 'breakdown' => $calculated['lines'], 'uploaded_amount' => $amount, 'storage_disk' => $disk, 'storage_path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'status' => $this->compare($amount, $calculated),
                ])->save();
                $invoice->events()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'action' => $old ? 'replaced' : 'uploaded']);

                return $invoice;
            });
        } catch (\Throwable $exception) {
            $this->storage->delete($disk, $path);

            throw $exception;
        }
        if ($old) {
            $this->storage->delete($old[0], $old[1]);
        }
        $this->activity->log(ActivityEvent::WriterInvoiceUploaded, $workspace, $user, $invoice, ['month' => $calculated['month']]);
        $this->notifier->send($workspace->id, $this->notifier->managers($workspace->id), 'writer_invoice.uploaded', "{$user->name} uploaded an invoice for {$month->format('F Y')}.".($invoice->status === WriterInvoiceStatus::Check ? ' It does not match the calculated amount.' : ''), 'accounting?tab=writers', "$invoice->id:".$invoice->events()->count());

        return $invoice;
    }

    public function overview(Workspace $workspace, User $user, CarbonImmutable $month): array
    {
        abort_unless($user->hasPermission('money.writer_invoices.view', $workspace), 403);
        $invoices = WriterInvoice::query()->whereBelongsTo($workspace)->whereDate('month', $month->startOfMonth())->with(['events.user:id,name', 'user:id,name'])->get()->keyBy('user_id');
        $writers = $this->writers->writers($workspace)->orderBy('name')->get()->concat($invoices->map->user)->unique('id');

        return $writers->map(function (User $writer) use ($workspace, $month, $invoices) {
            $pay = $this->calculate($workspace, $writer, $month);

            return ['writer' => $writer->only(['id', 'name']), 'pieces' => count($pay['lines']), 'words' => array_sum(array_column($pay['lines'], 'billable')), 'calculated' => $pay['total'], 'missing_rates' => $pay['missing_rates'], 'lines' => $pay['lines'], 'invoice' => $this->present($invoices[$writer->id] ?? null)];
        })->values()->all();
    }

    /** query: ask the writer. approve: allow payment, which needs its own permission. */
    public function review(Workspace $workspace, User $user, int $id, string $action, ?string $note): WriterInvoice
    {
        abort_unless($user->hasPermission($action === 'approve' ? 'money.payments.approve' : 'money.writer_invoices.review', $workspace), 403);

        return DB::transaction(function () use ($workspace, $user, $id, $action, $note) {
            $invoice = WriterInvoice::query()->whereBelongsTo($workspace)->with('user')->lockForUpdate()->findOrFail($id);
            $this->ensureOpen($invoice);
            // Compared again now: work may have been reopened since the upload.
            $pay = $this->calculate($workspace, $invoice->user, $invoice->month->toImmutable());
            $matches = $this->compare((float) $invoice->uploaded_amount, $pay) === WriterInvoiceStatus::Matched;
            if (blank($note) && ($action === 'query' || ! $matches)) {
                throw ValidationException::withMessages(['note' => $action === 'query' ? 'Say what the writer should check.' : 'The amounts do not match. Explain why you approve the difference.']);
            }
            $invoice->update(['status' => $action === 'approve' ? WriterInvoiceStatus::Approved : WriterInvoiceStatus::Queried, 'calculated_amount' => $pay['total'], 'breakdown' => $pay['lines']]);
            $invoice->events()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'action' => $action === 'approve' ? 'approved' : 'queried', 'note' => $note]);
            $this->activity->log($action === 'approve' ? ActivityEvent::WriterPaymentApproved : ActivityEvent::WriterInvoiceReviewed, $workspace, $user, $invoice, ['writer' => $invoice->user->name, 'month' => $pay['month']]);
            $this->notifier->send($workspace->id, [$invoice->user_id], 'writer_invoice.'.$action, $action === 'approve' ? "Your invoice for {$invoice->month->format('F Y')} was approved." : "Please check your invoice for {$invoice->month->format('F Y')}: $note", 'my-pay', "$invoice->id:".$invoice->events()->count());

            return $invoice;
        });
    }

    /** Approves every invoice of the month that matches the calculated pay. The others stay for a person to look at. */
    public function approveMatched(Workspace $workspace, User $user, CarbonImmutable $month): int
    {
        abort_unless($user->hasPermission('money.payments.approve', $workspace), 403);
        $approved = 0;
        foreach (WriterInvoice::query()->whereBelongsTo($workspace)->whereDate('month', $month->startOfMonth())->where('status', WriterInvoiceStatus::Matched)->pluck('id') as $id) {
            try {
                $this->review($workspace, $user, $id, 'approve', null);
                $approved++;
            } catch (ValidationException) {
                // Work was reopened since the upload, so it no longer matches.
            }
        }

        return $approved;
    }

    /** When the writers of a month are paid. Null until a Super Admin sets the day. */
    public function payRun(CarbonImmutable $month): ?string
    {
        $day = PortalDefaults::get('pay_run_day');

        return $day ? $month->startOfMonth()->addMonth()->addDays($day - 1)->toDateString() : null;
    }

    public function download(Workspace $workspace, User $user, int $id): Response
    {
        $invoice = WriterInvoice::query()->whereBelongsTo($workspace)->findOrFail($id);
        abort_unless(($invoice->user_id === $user->id && $user->hasPermission('money.own_pay.view', $workspace)) || $user->hasPermission('money.writer_invoices.view', $workspace), 404);

        return $this->storage->downloadFile($invoice->storage_disk, $invoice->storage_path, $invoice->original_name);
    }

    public function present(?WriterInvoice $invoice): ?array
    {
        return $invoice ? [
            'id' => $invoice->id, 'amount' => $invoice->uploaded_amount, 'calculated' => $invoice->calculated_amount, 'difference' => round((float) $invoice->uploaded_amount - (float) $invoice->calculated_amount, 2), 'file' => $invoice->original_name, 'status' => $invoice->status->value, 'status_label' => $invoice->status->label(), 'xero' => $invoice->xero_id ? ($invoice->xero_status ?: 'DRAFT') : null,
            'events' => $invoice->events->map(fn ($event) => ['action' => $event->action, 'note' => $event->note, 'by' => $event->relationLoaded('user') ? $event->user?->name : null, 'at' => $event->created_at?->toISOString()]),
        ] : null;
    }

    private function compare(float $amount, array $pay): WriterInvoiceStatus
    {
        return $pay['missing_rates'] === 0 && abs($amount - $pay['total']) <= self::TOLERANCE ? WriterInvoiceStatus::Matched : WriterInvoiceStatus::Check;
    }

    private function ensureOpen(?WriterInvoice $invoice): void
    {
        if ($invoice?->status === WriterInvoiceStatus::Approved) {
            throw ValidationException::withMessages(['status' => 'This invoice is already approved.']);
        }
    }
}
