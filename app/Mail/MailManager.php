<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\MailManager as FrameworkMailManager;

/** The framework's, building our Mailer: it names its own class in build(). */
class MailManager extends FrameworkMailManager
{
    public function build($config)
    {
        $mailer = new Mailer(
            $config['name'] ?? 'ondemand',
            $this->app['view'],
            $this->createSymfonyTransport($config),
            $this->app['events'],
        );

        if ($this->app->bound('queue')) {
            $mailer->setQueue($this->app['queue']);
        }

        return $mailer;
    }
}
