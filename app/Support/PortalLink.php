<?php

namespace App\Support;

use App\Models\Client;

/** The full address of a page of the client portal, for an email. Opening it needs a sign-in like any other page. */
class PortalLink
{
    public static function to(Client $client, string $path, array $query = []): string
    {
        // An account can have several clients; the page opens with the one the email is about.
        return url("/{$client->workspace->slug}/$path").'?'.http_build_query([...$query, 'client' => $client->id]);
    }
}
