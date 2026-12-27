<?php

namespace App\Services\Sales;

use App\Models\Lead;
use App\Services\Platform\PortalSender;
use Closure;
use Illuminate\Support\Str;

/**
 * Fills the variables of an email text: {{first_name}}, or {{first_name|there}}
 * with its own fallback. A column kept from an import works too, by its
 * heading. A variable without a value and without a fallback stays visible,
 * and such an email is never planned or sent.
 */
class EmailText
{
    /** Variable => what it holds. */
    public const VARIABLES = [
        'first_name' => 'First name of the contact, or "there"', 'last_name' => 'Last name', 'full_name' => 'Full name', 'company' => 'Company', 'website' => 'Website', 'category' => 'Industry or category',
        'city' => 'City', 'country' => 'Country', 'link' => 'Their proposal page', 'booking_link' => 'Link to book a call', 'matched_client' => 'A client in the same industry we may name',
        'sender_name' => 'Owner of the lead', 'sender_company' => 'Our company',
    ];

    private const SAME = ['name' => 'first_name', 'company_name' => 'company', 'industry' => 'category', 'personalisation_link' => 'link'];

    private const FALLBACK = ['first_name' => 'there', 'full_name' => 'there'];

    /** Without a value these take their paragraph with them, because the sentence makes no sense. */
    private const DROP = ['link', 'booking_link', 'matched_client'];

    private const PATTERN = '/\{\{\s*([^{}|]+?)\s*(?:\|([^{}]*))?\}\}/';

    /** @return array{subject: string, body: string} */
    public static function fill(Lead $lead, string $subject, string $body, ?string $link, ?string $bookingLink = null, ?Closure $reference = null): array
    {
        $name = Str::squish((string) $lead->contact_name);
        $extra = array_change_key_case($lead->extra ?? []);
        $values = [
            'first_name' => fn () => Str::before($name, ' '), 'last_name' => fn () => str_contains($name, ' ') ? Str::afterLast($name, ' ') : null, 'full_name' => fn () => $name,
            'company' => fn () => $lead->company, 'website' => fn () => LeadService::identity('', $lead->website) === 'name:' ? null : LeadService::identity('', $lead->website),
            'category' => fn () => $lead->industry, 'city' => fn () => $lead->city, 'country' => fn () => $lead->country, 'link' => fn () => $link, 'booking_link' => fn () => $bookingLink,
            'matched_client' => fn () => $reference ? $reference() : null, 'sender_name' => fn () => $lead->owner?->name ?? PortalSender::name(), 'sender_company' => fn () => PortalSender::name(),
        ];
        $value = function (string $key) use ($values, $extra): ?string {
            $found = isset($values[$key]) ? $values[$key]() : ($extra[$key] ?? null);

            return filled($found) ? Str::squish((string) $found) : null;
        };
        $replace = fn (string $text) => preg_replace_callback(self::PATTERN, fn ($match) => $value($key = self::key($match[1])) ?? (filled($match[2] ?? null) ? trim($match[2]) : (self::FALLBACK[$key] ?? $match[0])), $text);
        $kept = array_filter(explode("\n\n", str_replace("\r\n", "\n", $body)), function (string $paragraph) use ($value): bool {
            preg_match_all(self::PATTERN, $paragraph, $matches, PREG_SET_ORDER);

            return ! array_filter($matches, fn ($match) => in_array($key = self::key($match[1]), self::DROP, true) && blank($match[2] ?? null) && $value($key) === null);
        });

        return ['subject' => mb_substr(Str::squish($replace($subject)), 0, 200), 'body' => trim($replace(implode("\n\n", $kept)))];
    }

    /** The variables that are still in a text. @return list<string> */
    public static function open(string $text): array
    {
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    private static function key(string $name): string
    {
        $key = mb_strtolower(trim($name));

        return self::SAME[$key] ?? $key;
    }
}
