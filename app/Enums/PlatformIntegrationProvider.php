<?php

namespace App\Enums;

/**
 * Platform-level services (Super Admin, no workspace). Client-level providers
 * live in IntegrationProvider.
 */
enum PlatformIntegrationProvider: string
{
    case Upwork = 'upwork';
    case Anthropic = 'anthropic';
    case Google = 'google';
    case Xero = 'xero';
    case WhatsApp = 'whatsapp';
    case GooglePlaces = 'google_places';
    case Semrush = 'semrush';
    case Slack = 'slack';
    case Mail = 'mail';
    case Storage = 'storage';

    public function label(): string
    {
        return match ($this) {
            self::Upwork => 'Upwork',
            self::Anthropic => 'Claude (Anthropic)',
            self::Google => 'Google Workspace',
            self::Xero => 'Xero',
            self::WhatsApp => 'WhatsApp',
            self::GooglePlaces => 'Google Places',
            self::Semrush => 'Semrush',
            self::Slack => 'Slack',
            self::Mail => 'Mail server',
            self::Storage => 'File storage',
        };
    }

    public function authType(): IntegrationAuthType
    {
        return match ($this) {
            self::Upwork, self::Google, self::Xero => IntegrationAuthType::OAuth,
            self::WhatsApp => IntegrationAuthType::AccessToken,
            self::Anthropic, self::GooglePlaces, self::Semrush => IntegrationAuthType::ApiKey,
            self::Slack, self::Mail, self::Storage => IntegrationAuthType::Other,
        };
    }

    /**
     * @return array<int, array<string, string>>
     */
    public static function options(): array
    {
        return array_map(fn (self $provider) => [
            'value' => $provider->value,
            'label' => $provider->label(),
            'auth_type' => $provider->authType()->value,
        ], self::cases());
    }
}
