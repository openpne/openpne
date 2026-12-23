<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\MailManager as FrameworkMailManager;

/** The framework's, building our Mailer: it names its own class in build(). */
class MailManager extends FrameworkMailManager
{
    /** With the drivers a package has already registered on the one it replaces. */
    public static function replacing(FrameworkMailManager $manager): self
    {
        $ours = new self($manager->app);
        $ours->customCreators = $manager->customCreators;

        return $ours;
    }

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
