<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\MisplacedDots;
use Illuminate\Mail\Message as FrameworkMessage;

/**
 * Every recipient, and any other address set on the message, passes one of these two on its way to
 * Symfony, which refuses misplaced dots outside quotes; the configured mail.from does not (docs/internals/notifications.md, "Recipient addresses").
 */
class Message extends FrameworkMessage
{
    protected function createAddress($address, $name = null)
    {
        return parent::createAddress(is_string($address) ? MisplacedDots::quoted($address) : $address, $name);
    }

    protected function ensureAddressIsSafe($address)
    {
        $address = parent::ensureAddressIsSafe($address);

        return is_string($address) ? MisplacedDots::quoted($address) : $address;
    }
}
