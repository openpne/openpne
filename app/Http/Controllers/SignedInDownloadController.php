<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\UploadFile\UploadFileBox;
use App\Files\FileResponse;
use App\Http\Middleware\LandOnDownloadPage;
use App\Models\File;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Where a sign-in from a link to a file lands ({@see LandOnDownloadPage}): the file's address after PREFIX. */
class SignedInDownloadController extends Controller
{
    public const PREFIX = '/signed-in';

    /** Session key: the landing that has not started its download yet, so reloading it saves nothing again. */
    public const START = 'signed_in_download';

    public function legacy(Request $request, string $file): Response
    {
        $found = File::query()->find((int) strtok($file, '.'));

        return $this->land($request, $found !== null && ! UploadFileBox::isUpload($found) ? $found : null);
    }

    public function uploadBox(Request $request, string $file): Response
    {
        $found = File::query()->where('name', substr($file, 0, 40))->first();

        return $this->land($request, $found !== null && UploadFileBox::isUpload($found) ? $found : null);
    }

    /** A picture opens in the tab, a file that is not there for this viewer gets its 404, and Classic has no such page: all go on to the file. */
    private function land(Request $request, ?File $file): Response
    {
        $url = url(substr($request->getPathInfo(), strlen(self::PREFIX)));

        if ($file === null || ! Gate::allows('view', $file) || FileResponse::isRaster($file)
            || SurfaceResolver::resolve($request, 'uploadFile') === SurfaceResolver::CLASSIC) {
            return Inertia::location($url);
        }

        $start = $request->session()->get(self::START) === $request->url();
        // A login form older than an update is answered with a full visit back here, which starts the download.
        if (! $request->hasHeader('X-Inertia') || $request->header('X-Inertia-Version') === Inertia::getVersion()) {
            $request->session()->forget(self::START);
        }

        return Inertia::render('auth/download', [
            'url' => $url,
            'fileName' => (string) $file->original_filename !== '' ? $file->original_filename : 'file-'.$file->getKey(),
            'start' => $start,
        ])->toResponse($request);
    }
}
