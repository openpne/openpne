<?php

declare(strict_types=1);

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\FrankenPhp\FrankenPhpClient;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;

/*
 * What public/index.php does, for many requests in one process (docs/internals/worker-mode.md). FrankenPHP starts this
 * file, and starts it again when it ends. It stands outside public/, so that no web server answers with it.
 */

// A reader who leaves does not end the process that the next one needs.
ignore_user_abort(true);

$base = dirname(__DIR__, 2);
$storage = getenv('LARAVEL_STORAGE_PATH') ?: $base.'/storage';

require $base.'/vendor/autoload.php';
require $base.'/bootstrap/image-fast-path.php';
require $base.'/bootstrap/body-length-cap.php';

$client = new FrankenPhpClient;
$start = static function () use ($base, $client): Worker {
    $factory = new ApplicationFactory($base);
    $worker = new Worker($factory, $client);
    $worker->boot();

    // Registered here and not for every site. Its settings are given by hand: the provider adds none to a cached configuration.
    $app = $worker->application();
    $app['config']->set('octane', require $base.'/vendor/laravel/octane/config/octane.php');
    $app->register(OctaneServiceProvider::class);
    // Without them one person's session would be there for the next.
    if (! $app['events']->hasListeners(RequestReceived::class)) {
        throw new RuntimeException('Nothing clears what a request leaves behind.');
    }
    $factory->warm($app);

    return $worker;
};
$settings = static fn (string $env): string => @filemtime($env).' '.@fileinode($env).' '.@filesize($env);

$worker = $start();
$env = $worker->application()->environmentFilePath();
$read = $settings($env);

$limit = (int) ini_get('max_execution_time');
$handle = static function () use (&$worker, &$read, $start, $settings, $env, $client, $base, $storage, $limit): void {
    // PHP forgets these at the end of a request, which here never comes.
    clearstatcache();
    // The application is at the root of its address, as with index.php.
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $base.'/public/index.php';

    // A screen of the panel may have lifted it for its own request.
    set_time_limit($limit);

    if (! is_file($storage.'/framework/maintenance.php') && openpne_image_fast_path_serve($_SERVER, $_GET, $_COOKIE, $storage)) {
        return;
    }
    if (openpne_body_length_exceeded($_SERVER)) {
        openpne_send_body_too_large();

        return;
    }

    // Keys that were replaced hold from the next request on, as with index.php.
    if ($settings($env) !== $read) {
        $read = $settings($env);
        $worker->terminate();
        $worker = $start();
    }
    $worker->handle(...$client->marshalRequest(new RequestContext));
};

// What a library gathers over time ends with the process.
for ($served = 0; $served < 1000 && frankenphp_handle_request($handle); $served++) {
    $worker->operationReleased();
}

$worker->terminate();
