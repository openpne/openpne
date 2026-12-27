<?php

declare(strict_types=1);

namespace App\Listeners\Mail;

use App\Support\MailFromAddress;
use App\Support\MisplacedDots;
use App\Support\SiteMail;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Runs below every producer (notification, mailable, raw), so no mail class has to opt in
 * (docs/internals/notifications.md, "Mail headers").
 */
final class ApplyAdminMailAddress
{
    /** @return false|null false keeps the mail from being sent */
    public function handle(MessageSending $event): ?bool
    {
        if (! SiteMail::enabled()) {
            return false;
        }

        $email = $event->message;
        $admin = MisplacedDots::quoted(sns_admin_mail_address());
        if ($admin === '') {
            return null;
        }

        $from = $email->getFrom();
        $first = $from[0] ?? null;
        if (! MailFromAddress::isConfigured($first?->getAddress() ?? '')) {
            $email->from(new Address($admin, $first?->getName() ?: sns_name()));

            return null;
        }

        if ($email->getReplyTo() !== [] || ! MailFromAddress::isConfigured($admin)) {
            return null;
        }

        foreach ($from as $address) {
            if (strcasecmp($address->getAddress(), $admin) === 0) {
                return null;
            }
        }

        $email->replyTo(new Address($admin, sns_name()));

        return null;
    }
}
