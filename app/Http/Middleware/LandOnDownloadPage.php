<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\SignedInDownloadController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guest who followed a link to a file comes back, however they sign in, to the page that starts the
 * download: at the file's own address the browser saves it and leaves the login form on the screen.
 */
class LandOnDownloadPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $session = $request->session();

        if ($request->user('member') === null && $session->get('url.intended') === $request->fullUrl()) {
            $landing = url(SignedInDownloadController::PREFIX.$request->getPathInfo());
            $session->put(['url.intended' => $landing, SignedInDownloadController::START => $landing]);
        }

        return $response;
    }
}
