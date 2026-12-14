<?php

namespace App\Http\Controllers;

use App\Features\UploadFile\UploadFileBox;
use App\Files\FileResponse;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** An upload-box file at its pasted address; the extension after the name is only for the reader and is ignored. */
class UploadBoxFileController extends Controller
{
    public function show(Request $request, string $file, FileResponse $responses): Response
    {
        // The same full visit as LegacyUploadFileController, for the login redirect's Inertia landing.
        if ($request->hasHeader('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        $found = File::query()->where('name', substr($file, 0, 40))->firstOrFail();
        abort_unless(UploadFileBox::isUpload($found) && Gate::allows('view', $found), 404);

        $headers = ['Cache-Control' => 'private, max-age=0, must-revalidate'];

        return FileResponse::isRaster($found)
            ? $responses->inline($request, $found, $headers)
            : $responses->attachment($request, $found, $headers);
    }
}
