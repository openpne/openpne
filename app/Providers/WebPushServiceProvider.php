<?php

declare(strict_types=1);

namespace App\Providers;

use App\Notifications\Push\PushPatience;
use App\Outbound\PushClientFactory;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\WebPush;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushServiceProvider as PackageWebPushServiceProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Extends rather than replaces the package provider, so its VAPID, padding and report-handler setup
 * keeps landing across releases. `dont-discover` is belt and braces: manifest providers register
 * before the ones in bootstrap/providers.php, so this later binding wins either way.
 */
class WebPushServiceProvider extends PackageWebPushServiceProvider
{
    /**
     * The package's own binding with a logger added. Without one the library reports a PHP that has
     * neither gmp nor bcmath through trigger_error(), which Laravel throws, and nothing is ever sent.
     */
    public function boot(): void
    {
        parent::boot();

        $this->app->scoped(PushPatience::class);

        $config = $this->webPushConfig();

        $this->app->when(WebPushChannel::class)
            ->needs(WebPush::class)
            ->give(fn (): WebPush => (new WebPush(
                $this->webPushAuth(), [], $this->webPushClient($config['client_options']), new HttpFactory, new HttpFactory,
                logger: $this->app->make(LoggerInterface::class),
            ))
                ->setReuseVAPIDHeaders(true)
                ->setAutomaticPadding($config['automatic_padding']));
    }

    /** @param  array<string, mixed>  $options */
    protected function webPushClient(array $options): ClientInterface
    {
        return (new PushClientFactory)->make($options, fn (float $seconds) => $this->app->make(PushPatience::class)->transferred($seconds));
    }
}
