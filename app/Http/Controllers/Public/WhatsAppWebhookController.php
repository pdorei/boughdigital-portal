<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\Connectors\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Called by Meta. Nothing in a request is read before its signature is checked. */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private WhatsAppService $whatsapp) {}

    /** Meta asks once whether this address is ours. PHP turns the dots of the parameter names into underscores. */
    public function verify(Request $request): Response
    {
        abort_unless($this->whatsapp->verifies((string) $request->query('hub_mode'), (string) $request->query('hub_verify_token')), 403);

        return response(mb_substr((string) $request->query('hub_challenge'), 0, 200), 200, ['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function receive(Request $request): Response
    {
        abort_unless($this->whatsapp->signed($request->getContent(), (string) $request->header('X-Hub-Signature-256')), 403);
        $this->whatsapp->receive($request->json()->all());

        return response('', 200);
    }
}
