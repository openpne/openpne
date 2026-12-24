<?php

namespace App\Http\Controllers;

use App\Features\UploadFile\UploadFileBox;
use App\Files\FileResponse;
use App\Http\Controllers\Concerns\AnswersFileAfterSignIn;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * OpenPNE 3's opUploadFilePlugin `f/show`: the row is found by the leading id and whatever follows the
 * first dot is ignored, as OpenPNE 3 ignored the extension.
 */
class LegacyUploadFileController extends Controller
{
    use AnswersFileAfterSignIn;

    public function show(Request $request, string $file, FileResponse $responses): Response
    {
        $found = File::query()->find((int) strtok($file, '.'));
        // An upload-box file answers only at its unguessable name, so ids cannot be walked to it.
        $found = $found !== null && ! UploadFileBox::isUpload($found) && Gate::allows('view', $found) ? $found : null;

        if ($landing = $this->afterSignIn($request, $found)) {
            return $landing;
        }

        abort_if($found === null, 404);

        $headers = ['Cache-Control' => 'private, max-age=0, must-revalidate'];

        return FileResponse::isRaster($found)
            ? $responses->inline($request, $found, $headers)
            : $responses->attachment($request, $found, $headers);
    }
}
