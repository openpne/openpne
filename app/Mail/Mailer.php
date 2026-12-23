<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailer as FrameworkMailer;

class Mailer extends FrameworkMailer
{
    protected function createMessage()
    {
        return new Message(parent::createMessage()->getSymfonyMessage());
    }
}
