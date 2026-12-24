<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Files\FileListScreen;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Filament\Support\PanelActor;
use App\Filament\Support\PanelOperationRecorder;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\UploadLimit;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Support\SameOriginReferer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class FilesController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('files', (new FileListScreen)->toProps($request));
    }

    /** Ownerless and marked public: the picture is meant for custom HTML and CSS, so guests are served it too. */
    public function store(Request $request, FileUploader $uploader, RecordAdminOperation $record): RedirectResponse
    {
        $side = UploadLimit::dimension();
        $request->validate(['image' => [
            'bail', 'required', 'file', 'mimetypes:'.implode(',', FileListScreen::UPLOAD_TYPES),
            'max:'.UploadLimit::kilobytes(), "dimensions:max_width={$side},max_height={$side}",
        ]], attributes: ['image' => __('Image')]);

        try {
            $file = $uploader->store($request->file('image'), explicitVisibility: File::VISIBILITY_PUBLIC);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['image' => $e::userMessage()]);
        }
        $record(AdminOperationType::FileUploaded, PanelActor::current(), subject: AdminOperationSubject::File, subjectId: (int) $file->getKey());

        // At the top of the whole list, where it stands first.
        return redirect(FileListScreen::getUrl(), 303)->with('status', __('Image uploaded').' '.__('Public URL: :url', ['url' => $file->publicUrl()]));
    }

    public function destroy(Request $request, PanelOperationRecorder $recorder): RedirectResponse
    {
        /** @var list<int> $ids */
        $ids = $request->validate([
            'ids' => ['required', 'list', 'max:'.FileListScreen::MAX_CHOSEN],
            'ids.*' => ['integer', 'min:1'],
        ])['ids'];
        $files = File::query()->whereIntegerInRaw('id', $ids)->get();

        $list = redirect(SameOriginReferer::or($request, FileListScreen::getUrl()), 303);
        if ($files->isEmpty()) {
            return $list->with('error', __('This has already been deleted.'));
        }

        if (count($ids) === 1) {
            $recorder->deleting($files->sole(), static fn () => $files->sole()->delete());

            return $list->with('status', __('Deleted.'));
        }
        $failed = 0;
        $count = $recorder->deletingTogether(File::class, $files->modelKeys(), static function () use ($files, &$failed): void {
            // One by one, as it is the model's events that remove the bytes; one that fails does not keep the rest.
            foreach ($files as $file) {
                try {
                    $file->delete();
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        });

        return $failed > 0
            ? $list->with('error', __('Files deleted: :deleted. Files that could not be deleted: :failed.', ['deleted' => $count, 'failed' => $failed]))
            : $list->with('status', $count === 1 ? __('1 file deleted.') : __(':count files deleted.', ['count' => $count]));
    }
}
