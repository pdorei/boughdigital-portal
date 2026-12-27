<?php

namespace App\Services\Messaging;

use App\Enums\PlatformIntegrationProvider;
use App\Models\InboxMessage;
use App\Services\Connectors\GmailService;
use App\Services\Integrations\PlatformIntegrationService;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The single way email with portal content leaves the portal. The
 * default mode, dry_run, records the message as simulated and sends nothing.
 * Callers are the outbox (after approval), the outreach schedule and the
 * notification copies staff asked for and invitations to new staff. Nothing else may use it.
 */
class OutboundMail
{
    /** The Gmail conversation the last email went into. */
    public ?string $threadId = null;

    public static function isLive(): bool
    {
        return in_array(config('portal.outbound_mail'), ['mail', 'gmail'], true);
    }

    /**
     * @param  list<array{name: string, content: string, mime: ?string}>  $attachments
     * @param  ?int  $workspaceId  the workspace that writes; without it (copies for staff) the normal mailer is used
     * @param  ?InboxMessage  $answers  the email this is a reply to, so it stays in the same conversation
     * @param  ?string  $threadId  the conversation it belongs to when nobody has answered yet
     * @return string how it was delivered: mail, gmail or simulated
     */
    public function send(string $to, string $subject, string $body, array $attachments = [], ?string $unsubscribeUrl = null, ?int $workspaceId = null, ?InboxMessage $answers = null, ?string $threadId = null): string
    {
        $this->threadId = null;
        if (! self::isLive()) {
            return 'simulated';
        }
        if ($workspaceId && config('portal.outbound_mail') === 'gmail') {
            // Resolved here: the mailbox also reads mail into the inbox, which sends through this class.
            $this->threadId = app(GmailService::class)->send($workspaceId, $to, $subject, $body, $attachments, $unsubscribeUrl, $answers?->thread_id ?? $threadId, $answers?->mail_id) ?: null;

            return 'gmail';
        }

        try {
            if (config('mail.default') === 'log') {
                throw new TransportException('MAIL_MAILER is "log", so nothing would be sent.');
            }
            $this->viaServer($to, $subject, $body, $attachments, $unsubscribeUrl);
        } catch (TransportExceptionInterface $exception) {
            app(PlatformIntegrationService::class)->answered(PlatformIntegrationProvider::Mail, 'The mail server did not take an email. Test the connection, and check the address, user name and password in the server settings.');

            throw $exception;
        }
        app(PlatformIntegrationService::class)->answered(PlatformIntegrationProvider::Mail, null);

        return 'mail';
    }

    private function viaServer(string $to, string $subject, string $body, array $attachments, ?string $unsubscribeUrl): void
    {
        Mail::raw($body, function ($message) use ($to, $subject, $attachments, $unsubscribeUrl): void {
            $message->to($to)->subject($subject);
            foreach ($attachments as $file) {
                $message->attachData($file['content'], $file['name'], array_filter(['mime' => $file['mime']]));
            }
            if ($unsubscribeUrl) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', "<$unsubscribeUrl>");
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        });
    }
}
