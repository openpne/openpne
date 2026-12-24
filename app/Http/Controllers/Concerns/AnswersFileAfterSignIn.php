<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Files\FileResponse;
use App\Models\File;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Modern login redirect lands on a file's address through the Inertia router, which would show the
 * bytes as an error.
 */
trait AnswersFileAfterSignIn
{
    /**
     * Null for any other request. A picture, or a file that is not there for this viewer, is a full visit; a
     * download gets a page that starts it, as the browser saves it and leaves the login form on the screen.
     *
     * @param  ?File  $file  null when the viewer may not have it
     */
    private function afterSignIn(Request $request, ?File $file): ?Response
    {
        if (! $request->hasHeader('X-Inertia')) {
            return null;
        }

        if ($file === null || FileResponse::isRaster($file)) {
            return Inertia::location($request->fullUrl());
        }

        return Inertia::render('auth/download', [
            'url' => $request->fullUrl(),
            'fileName' => (string) $file->original_filename !== '' ? $file->original_filename : 'file-'.$file->getKey(),
        ])->toResponse($request);
    }
}
