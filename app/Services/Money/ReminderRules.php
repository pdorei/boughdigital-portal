<?php

namespace App\Services\Money;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Support\Tenancy\DatabaseContext;

/**
 * What a reminder about an invoice may say, and when it may no longer leave.
 * A Team Leader reads and approves it, and they never see what a client pays.
 */
final class ReminderRules
{
    private const CURRENCY = '(?:AUD|USD|EUR|GBP|A\$|US\$|\$|€|£)';

    public const NO_AMOUNT = 'Leave the amount out. The client\'s Team Leader reads this reminder and may not see prices.';

    /** Locks the invoice until the transaction ends, so nobody can mark it paid while its reminder leaves. */
    public static function invoice(OutboxMessage $message): ?Invoice
    {
        // Read for the workspace, because a Team Leader has no access to invoices.
        return $message->invoice_id ? DatabaseContext::forWorkspace($message->workspace_id, fn () => Invoice::query()->where('workspace_id', $message->workspace_id)->lockForUpdate()->find($message->invoice_id)) : null;
    }

    /** Why this reminder may not leave any more, or null when it may. */
    public static function stop(OutboxMessage $message, ?Invoice $invoice): ?string
    {
        return match (true) {
            $invoice === null => 'The invoice of this reminder no longer exists.',
            $invoice->status === InvoiceStatus::Paid => "Invoice $invoice->number was paid".($invoice->paid_at ? " on {$invoice->paid_at->format('j F Y')}" : '').', so this reminder was cancelled.',
            $invoice->status !== InvoiceStatus::Issued => "Invoice $invoice->number was cancelled, so this reminder was cancelled too.",
            OutboxMessage::query()->where('invoice_id', $invoice->id)->where('id', '>', $message->id)->exists() => self::REPLACED,
            default => null,
        };
    }

    public const REPLACED = 'A newer reminder about this invoice replaced this one.';

    public static function mentionsAmount(string $text, ?Invoice $invoice): bool
    {
        if (preg_match('/'.self::CURRENCY.'\s?\d|\d\s?(?:AUD|USD|EUR|GBP|dollars?|euros?|pounds?|€|£)(?![a-z])/iu', $text)) {
            return true;
        }
        if (! $invoice) {
            return false;
        }
        // Its number and date are allowed, also when they happen to look like the amount.
        $rest = str_replace(["nvoice $invoice->number", $invoice->due_date->format('j F Y')], ' ', $text);
        foreach ([$invoice->total, $invoice->subtotal, $invoice->gst_amount] as $amount) {
            $amount = (float) $amount;
            $whole = $amount >= 100 && floor($amount) === $amount ? [number_format($amount), number_format($amount, 0, '', '')] : [];
            foreach ($amount > 0 ? [number_format($amount, 2), number_format($amount, 2, '.', ''), number_format($amount, 2, ',', '.'), ...$whole] : [] as $written) {
                if (preg_match('/(?<![\d.,])'.preg_quote($written, '/').'(?!\d|[.,]\d)/', $rest)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Reminders of before this rule named the amount. They keep their text; people without access to invoices read it without. */
    public static function withoutAmount(string $text): string
    {
        return preg_replace('/(?: for)? ?'.self::CURRENCY.'\s?\d(?:[\d,.]*\d)?/u', '', $text);
    }
}
