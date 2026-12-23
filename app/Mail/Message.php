<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\MisplacedDots;
use Illuminate\Mail\Message as FrameworkMessage;

/**
 * Every address a mail is given passes one of these two on its way to Symfony, which refuses misplaced
 * dots outside quotes (docs/internals/notifications.md, "Recipient addresses").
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
