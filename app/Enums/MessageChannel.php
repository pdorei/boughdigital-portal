<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum MessageChannel: string
{
    use HasOptions;

    case Email = 'email';
    case Upwork = 'upwork';
    case Whatsapp = 'whatsapp';
    case Portal = 'portal';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::Upwork => 'Upwork',
            self::Whatsapp => 'WhatsApp',
            self::Portal => 'Portal',
        };
    }
}
