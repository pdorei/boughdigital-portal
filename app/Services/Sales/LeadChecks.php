<?php

namespace App\Services\Sales;

use App\Enums\ClientStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Notifications\PortalNotifier;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Str;

/**
 * What every lead passes before it enters the lead database, however it gets
 * there: added or edited by a person, imported, found by a search, from
 * Upwork or a former client. Everything is read once, so a file of thousands
 * of rows follows the same rules as a single lead.
 *
 * Someone who unsubscribed, came back or was blocked is never admitted. The
 * same email address, or a client we work with, needs an Admin and a reason.
 */
class LeadChecks
{
    public const WEBSITE = 'website';

    public const EMAIL = 'email';

    public const BLOCKED = 'blocked';

    public const SAME_WEBSITE = 'same_website';

    public const SAME_EMAIL = 'same_email';

    public const CLIENT = 'client';

    /** An Admin may decide about these, with a reason. */
    private const OVERRIDABLE = [self::SAME_EMAIL, self::CLIENT];

    /** What people type when there is nothing to fill in. */
    private const NOTHING = ['-', 'n/a', 'na', 'none', 'nil'];

    /** @var array<string, int|string> a lead, or the row of the file it is on */
    private array $websites = [];

    /** @var array<string, int|string> */
    private array $emails = [];

    /** @var array<int, string> */
    private array $companies = [];

    /** @var array<string, string> address or "@domain" => reason */
    private array $blocked = [];

    /** @var array<string, string> website, name, address or "@domain" of a client we work with => its name */
    private array $clients = [];

    public static function for(Workspace $workspace): self
    {
        // Asked for the whole workspace: Sales cannot see clients, and a hidden match must not read as "no".
        return DatabaseContext::forWorkspace($workspace, function () use ($workspace) {
            $checks = new self;
            foreach (Lead::query()->whereBelongsTo($workspace)->latest('id')->toBase()->get(['id', 'identity', 'email', 'company']) as $lead) {
                $checks->companies[$lead->id] = $lead->company;
                $checks->websites[$lead->identity] = $lead->id;
                if (filled($lead->email)) {
                    $checks->emails[self::address($lead->email)] = $lead->id;
                }
            }
            $checks->blocked = EmailSuppression::query()->whereBelongsTo($workspace)->pluck('reason', 'email')->all();
            // A former client may be approached again.
            $clients = Client::query()->whereBelongsTo($workspace)->where('status', '!=', ClientStatus::Archived)->get(['id', 'name', 'website_url'])->keyBy('id');
            foreach ($clients as $client) {
                if ($name = Str::slug($client->name)) {
                    $checks->clients["name:$name"] = $client->name;
                }
                if ($host = self::host($client->website_url)) {
                    $checks->clients[$host] = $checks->clients["@$host"] = $client->name;
                }
            }
            $people = ClientContact::query()->whereIn('client_id', $clients->keys())->whereNotNull('email')->toBase()->get(['client_id', 'email'])
                ->concat(User::query()->join('user_client_access as access', 'access.user_id', '=', 'users.id')->whereIn('access.client_id', $clients->keys())
                    ->whereHas('memberships', fn ($q) => $q->where('workspace_id', $workspace->id)->where('role', UserRole::Client))->toBase()->get(['access.client_id', 'users.email']));
            foreach ($people as $person) {
                $address = self::address($person->email);
                $checks->clients[$address] = $clients[$person->client_id]->name;
                if (! in_array($domain = self::domain($address), LeadService::PUBLIC_MAIL, true)) {
                    $checks->clients["@$domain"] = $clients[$person->client_id]->name;
                }
            }

            return $checks;
        });
    }

    /** The website as it is kept, or null when nothing was filled in. False when it is not a website. */
    public static function website(?string $text): string|false|null
    {
        $text = trim((string) $text);
        if ($text === '' || in_array(mb_strtolower($text), self::NOTHING, true)) {
            return null;
        }
        $url = LeadService::normaliseWebsite($text);

        return $url && str_contains((string) self::host($url), '.') ? $url : false;
    }

    /**
     * Everything that stops this lead, the most important first.
     *
     * @param  array{company?: ?string, website?: ?string, email?: ?string}  $lead  what is new; leave out what did not change
     * @param  bool  $mayKnow  the person manages clients, so a client may be named
     * @return list<array{code: string, field: string, message: string, can_override: bool, lead_id?: int}>
     */
    public function findings(array $lead, bool $mayKnow, ?Lead $except = null): array
    {
        $found = [];
        $add = function (string $code, string $field, string $message, array $more = []) use (&$found, $mayKnow): void {
            $found[$code] ??= ['code' => $code, 'field' => $field, 'message' => $message, 'can_override' => $mayKnow && in_array($code, self::OVERRIDABLE, true), ...$more];
        };
        $website = self::website($lead['website'] ?? null);
        $host = $website ? self::host($website) : null;
        $email = self::address($lead['email'] ?? null);
        if ($website === false) {
            $add(self::WEBSITE, 'website', 'This is not a website address: '.Str::limit(trim((string) $lead['website']), 80).'.');
        }
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $add(self::EMAIL, 'email', 'This is not an email address: '.Str::limit($email, 80).'.');
            $email = '';
        }

        $reason = $email === '' ? null : $this->blocked[$email] ?? $this->blocked['@'.self::domain($email)] ?? null;
        if ($reason ??= $host ? $this->blocked["@$host"] ?? null : null) {
            $add(self::BLOCKED, $email === '' ? 'website' : 'email', match ($reason) {
                CommercialEmail::UNSUBSCRIBED => 'This address has unsubscribed. Nobody may write to it again.',
                CommercialEmail::BOUNCED => 'Email to this address came back. Find another address.',
                default => 'This address is on the do-not-contact list.',
            });
        }

        $identity = $host ?? (filled($lead['company'] ?? null) && $website === null ? LeadService::identity($lead['company'], null) : null);
        if ($identity && ($known = $this->websites[$identity] ?? null) && $known !== $except?->id) {
            $add(self::SAME_WEBSITE, $host ? 'website' : 'company', $this->already($known, $host ? 'website' : 'name'), is_int($known) ? ['lead_id' => $known] : []);
        }
        // A lead that is a client already was checked when it became one.
        $client = $except?->client_id ? null : ($host ? $this->clients[$host] ?? null : null)
            ?? ($email !== '' ? $this->clients[$email] ?? $this->clients['@'.self::domain($email)] ?? null : null)
            ?? (filled($lead['company'] ?? null) ? $this->clients['name:'.Str::slug($lead['company'])] ?? null : null);
        if ($client) {
            $add(self::CLIENT, 'company', $mayKnow ? "This looks like a client we work with: $client." : 'An Admin has to check this company before it can be added.');
        }
        if ($email !== '' && ($known = $this->emails[$email] ?? null) && $known !== $except?->id) {
            $add(self::SAME_EMAIL, 'email', $this->already($known, 'email address'), is_int($known) ? ['lead_id' => $known] : []);
        }

        return array_values($found);
    }

    /** So the next row of the same file is compared with this one too. */
    public function remember(string $identity, ?string $email, int $row): void
    {
        $this->websites[$identity] ??= "row $row";
        if (filled($email)) {
            $this->emails[self::address($email)] ??= "row $row";
        }
    }

    /**
     * Stops here when a check fails, unless an Admin gave a reason and may decide about everything that was found.
     *
     * @return ?array{checks: list<string>, reason: string, by: int, name: string, at: string} what to keep with the lead
     */
    public static function admit(Workspace $workspace, User $user, array $lead, ?string $reason = null, ?Lead $except = null): ?array
    {
        $checks = self::for($workspace);
        $admin = self::isAdmin($user, $workspace);
        $found = $checks->findings($lead, $admin, $except);
        if ($found === []) {
            return null;
        }
        $codes = array_column($found, 'code');
        if ($admin && filled($reason) && ! array_diff($codes, self::OVERRIDABLE)) {
            return ['checks' => $codes, 'reason' => mb_substr(trim($reason), 0, 300), 'by' => $user->id, 'name' => $user->name, 'at' => now()->toISOString()];
        }
        if (! $admin && in_array(self::CLIENT, $codes, true) && ! array_diff($codes, self::OVERRIDABLE)) {
            self::askAdmin($workspace, $user, [(string) ($lead['company'] ?? $except?->company)]);
        }
        $leads = Lead::query()->whereBelongsTo($workspace)->with('owner:id,name')->findMany(array_filter(array_column($found, 'lead_id')))->keyBy('id');

        throw LeadRefused::because(array_map(function (array $row) use ($leads): array {
            $existing = $leads->get($row['lead_id'] ?? 0);
            unset($row['lead_id']);

            return $existing ? [...$row, 'lead' => [...$existing->only(['id', 'company', 'website']), 'status_label' => $existing->status->label(), 'owner' => $existing->owner?->name]] : $row;
        }, $found));
    }

    /** Tells the Admins, who can open the client, which companies wait for them. @param list<string> $companies */
    public static function askAdmin(Workspace $workspace, User $user, array $companies): void
    {
        $companies = array_values(array_unique(array_filter($companies)));
        if ($companies === []) {
            return;
        }
        $names = implode(', ', array_slice($companies, 0, 5)).(count($companies) > 5 ? ' and '.(count($companies) - 5).' more' : '');
        $notifier = app(PortalNotifier::class);
        // Once a day for the same companies, however often somebody tries.
        $notifier->send($workspace->id, $notifier->managers($workspace->id), 'lead.needs_admin', mb_substr("{$user->name} wants to add as a lead: $names. It looks like a client we work with. An Admin can add it with a reason.", 0, 500), 'sales?tab=leads', sha1(now()->toDateString().implode('|', $companies)));
    }

    public static function isAdmin(User $user, Workspace $workspace): bool
    {
        return in_array($user->roleInWorkspace($workspace), [UserRole::SuperAdmin, UserRole::Admin], true);
    }

    private function already(int|string $known, string $what): string
    {
        if (is_string($known)) {
            return "Same $what as $known of this file.";
        }

        return "This $what is already used by a lead: ".($this->companies[$known] ?? '').'.';
    }

    private static function address(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    private static function domain(string $email): string
    {
        return substr(strrchr($email, '@') ?: '', 1);
    }

    private static function host(?string $website): ?string
    {
        return filled($website) && ! str_starts_with($host = LeadService::identity('', $website), 'name:') ? $host : null;
    }
}
