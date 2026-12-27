<?php

namespace App\Enums;

use App\Services\Connectors\TrackerSheetService;

/**
 * The catalogue of services a client can be connected to. Google ones are read
 * with the agency's own Google account (Admin > Connections), so a client only
 * gives that account access and the portal keeps an ID. WordPress needs a user
 * name and an application password. The social ones are listed but not built.
 */
enum IntegrationProvider: string
{
    case GoogleAnalytics = 'google_analytics';
    case GoogleSearchConsole = 'google_search_console';
    case Semrush = 'semrush';
    case GoogleSheet = 'google_sheet';
    case GoogleBusiness = 'google_business';
    case WordPress = 'wordpress';
    case UpworkContract = 'upwork_contract';
    case Xero = 'xero';
    case WhatsApp = 'whatsapp';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case LinkedIn = 'linkedin';
    case YouTube = 'youtube';
    case X = 'x';

    public function label(): string
    {
        return match ($this) {
            self::GoogleAnalytics => 'Google Analytics 4',
            self::GoogleSearchConsole => 'Google Search Console',
            self::Semrush => 'Semrush',
            self::GoogleSheet => 'Google Sheet tracker',
            self::GoogleBusiness => 'Google Business Profile',
            self::WordPress => 'WordPress',
            self::UpworkContract => 'Upwork contract',
            self::Xero => 'Xero contact',
            self::WhatsApp => 'WhatsApp',
            self::Facebook => 'Facebook',
            self::Instagram => 'Instagram',
            self::LinkedIn => 'LinkedIn',
            self::YouTube => 'YouTube',
            self::X => 'X',
        };
    }

    public function authType(): IntegrationAuthType
    {
        return match ($this) {
            // Searches use the agency's own key from Connections; a client only has a project there.
            self::Semrush, self::GoogleAnalytics, self::GoogleSearchConsole, self::GoogleBusiness, self::GoogleSheet, self::WordPress, self::UpworkContract, self::Xero, self::WhatsApp => IntegrationAuthType::Reference,
            default => IntegrationAuthType::OAuth,
        };
    }

    /**
     * OAuth consent flows are not built yet, so those providers cannot be saved.
     */
    public function isAvailable(): bool
    {
        return $this->authType() !== IntegrationAuthType::OAuth;
    }

    /** What to enter for a link or ID, and whether it has to be a web address. */
    public function reference(): ?array
    {
        return match ($this) {
            self::GoogleAnalytics => ['hint' => 'Property ID, numbers only', 'link' => false],
            self::GoogleSearchConsole => ['hint' => 'Property as Search Console shows it, for example sc-domain:client.com', 'link' => false],
            self::GoogleBusiness => ['hint' => 'Location, as accounts/123/locations/456', 'link' => false],
            self::Semrush => ['hint' => 'Project ID, the number in the address of the Semrush project', 'link' => false, 'digits' => true],
            self::GoogleSheet => ['hint' => 'Link to the tracker, starting with https://docs.google.com', 'link' => true],
            self::WordPress => ['hint' => 'Address of the WordPress dashboard, starting with https://', 'link' => true],
            self::UpworkContract => ['hint' => 'Contract ID or link', 'link' => false],
            self::Xero => ['hint' => 'Contact name or ID in Xero', 'link' => false],
            self::WhatsApp => ['hint' => 'Phone number with country code', 'link' => false],
            default => null,
        };
    }

    /**
     * More to enter beside the link or ID. A secret one is stored and never shown again.
     *
     * @return list<array{name: string, label: string, secret: bool, placeholder: string}>
     */
    public function extras(): array
    {
        $field = fn (string $name, string $label, bool $secret = false, string $placeholder = '') => compact('name', 'label', 'secret', 'placeholder');

        return match ($this) {
            self::WordPress => [$field('username', 'User name for uploads'), $field('app_password', 'Application password', true)],
            self::GoogleSheet => [$field('tab', 'Name of the tab', placeholder: 'The first tab'), ...array_map(fn ($key, $column) => $field("column_$key", "Column for: $column[0]", placeholder: $column[0]), array_keys(TrackerSheetService::COLUMNS), TrackerSheetService::COLUMNS)],
            self::Semrush => [$field('campaign', 'Position Tracking campaign ID', placeholder: 'Only when the project has several')],
            default => [],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function options(): array
    {
        return array_map(fn (self $provider) => [
            'value' => $provider->value,
            'label' => $provider->label(),
            'auth_type' => $provider->authType()->value,
            'available' => $provider->isAvailable(),
            'reference' => $provider->reference(),
            'extras' => $provider->extras(),
        ], self::cases());
    }
}
