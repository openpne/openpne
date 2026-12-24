<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
// Honor LARAVEL_STORAGE_PATH (see bootstrap/app.php) so this pre-boot check finds
// the maintenance file under a relocated storage directory.
$storagePath = getenv('LARAVEL_STORAGE_PATH') ?: __DIR__.'/../storage';
if (file_exists($maintenance = $storagePath.'/framework/maintenance.php')) {
    // Not to be kept: a browser that asked while the site was down would show this page on going back later. Taken
    // back when the file hands the request on, since the application says it for itself.
    header('Cache-Control: no-store');
    require $maintenance;
    header_remove('Cache-Control');
}

// A signed variant URL is answered from the image cache without booting the framework
// (docs/internals/images.md, "The fast path").
require __DIR__.'/../bootstrap/image-fast-path.php';
if (openpne_image_fast_path_serve($_SERVER, $_GET, $_COOKIE, $storagePath)) {
    exit;
}

// A body that is not a form is refused past its limit before anything decodes it
// (docs/internals/security.md, "Request body length").
require __DIR__.'/../bootstrap/body-length-cap.php';
if (openpne_body_length_exceeded($_SERVER)) {
    openpne_refuse_body_length();
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
