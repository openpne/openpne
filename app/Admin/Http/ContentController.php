<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Content\ContentKind;
use App\Admin\Content\ContentScreen;
use App\Admin\Content\PostReading;
use App\Admin\Operations\PanelOperationRecorder;
use App\Http\Controllers\Controller;
use App\Support\SameOriginReferer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ContentController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('posts', (new ContentScreen)->toProps($request));
    }

    public function read(ContentKind $kind, int $id): JsonResponse
    {
        $record = $kind->model()::query()->find($id);
        abort_if($record === null || ! PostReading::allows($record), 404);

        return response()->json(PostReading::of($record));
    }

    public function destroy(Request $request, ContentKind $kind, int $id, PanelOperationRecorder $recorder): RedirectResponse
    {
        $list = redirect(SameOriginReferer::or($request, ContentScreen::urlFor($kind)), 303);
        $record = $kind->model()::query()->find($id);
        if ($record === null) {
            return $list->with('error', __('This has already been deleted.'));
        }

        try {
            $recorder->deleting($record, fn () => $kind->delete($record));
        } catch (ModelNotFoundException) {
            return $list->with('error', __('This has already been deleted.')); // with the post it hung on, meanwhile
        }

        return $list->with('status', $kind === ContentKind::Participants ? __('The member was taken out of the event.') : __('Deleted.'));
    }
}
