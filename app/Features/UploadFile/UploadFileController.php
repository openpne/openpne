<?php

namespace App\Features\UploadFile;

use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\PostImages;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\UploadFile\StoreUploadFileRequest;
use App\Models\File;
use App\Models\Member;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class UploadFileController extends Controller
{
    use RespondsWithSurface;

    public function index(Request $request): View|InertiaResponse
    {
        $files = UploadFileBox::for($this->viewer())
            ->select('files.*')
            ->selectRaw('exists (select 1 from member_uploads where member_uploads.file_id = files.id) as box_upload')
            ->orderByDesc('files.id')
            ->paginate(20);

        $rows = array_map(self::row(...), $files->items());
        $uploaded = $request->session()->get('uploaded');

        return $this->respondWith($request, 'upload_file', [
            SurfaceResolver::CLASSIC => fn (): View => view('upload_file.index', [
                'files' => $files,
                'rows' => $rows,
                'uploaded' => $uploaded,
            ]),
            SurfaceResolver::MODERN => fn (): InertiaResponse => Inertia::render('upload-file/index', [
                'files' => [
                    'data' => $rows,
                    'meta' => [
                        'currentPage' => $files->currentPage(),
                        'lastPage' => $files->lastPage(),
                        'perPage' => $files->perPage(),
                        'total' => $files->total(),
                    ],
                ],
                'uploaded' => $uploaded,
            ]),
        ]);
    }

    public function store(StoreUploadFileRequest $request, PostImages $images): RedirectResponse
    {
        $member = $this->viewer();

        try {
            $file = $images->compensating(function (callable $store) use ($request, $member): File {
                // The lock WithdrawMember::deleteMemberRow takes: a row delete that commits first 404s here, one that waits leaves the file to its purge.
                Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
                $file = $store($request->file('file'), 'member', (int) $member->getKey());
                DB::table('member_uploads')->insert(['file_id' => $file->getKey(), 'created_at' => now()]);

                return $file;
            });
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['file' => [$e::userMessage()]]);
        }

        return redirect()->route('upload_file.index')
            ->with('status', __('File uploaded.'))
            ->with('uploaded', (int) $file->getKey());
    }

    public function destroy(int $file): RedirectResponse
    {
        UploadFileBox::for($this->viewer())->whereKey($file)->firstOrFail()->delete();

        return redirect()->route('upload_file.index')
            ->with('status', __('File deleted.'));
    }

    /** @return array{id: int, name: string, size: int, createdAt: string|null, url: string} */
    private static function row(File $file): array
    {
        return [
            'id' => (int) $file->getKey(),
            // OpenPNE 3's column was nullable, and a nameless row could not be told from the next.
            'name' => (string) $file->original_filename !== '' ? $file->original_filename : $file->name,
            'size' => (int) $file->byte_size,
            'createdAt' => $file->created_at?->toIso8601String(),
            'url' => UploadFileBox::shareUrl($file, (bool) $file->getAttribute('box_upload')),
        ];
    }
}
