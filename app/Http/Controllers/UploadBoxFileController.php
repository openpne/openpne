<?php

namespace App\Http\Controllers;

use App\Features\UploadFile\UploadFileBox;
use App\Files\FileResponse;
use App\Http\Controllers\Concerns\AnswersFileAfterSignIn;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** An upload-box file at its pasted address; the extension after the name is only for the reader and is ignored. */
class UploadBoxFileController extends Controller
{
    use AnswersFileAfterSignIn;

    public function show(Request $request, string $file, FileResponse $responses): Response
    {
        $found = File::query()->where('name', substr($file, 0, 40))->first();
        $found = $found !== null && UploadFileBox::isUpload($found) && Gate::allows('view', $found) ? $found : null;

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
