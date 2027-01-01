<?php

namespace App\Features\Diary;

use App\Compat\RouteParityRegistry;
use App\Features\Diary\Actions\CreateComment;
use App\Features\Diary\Actions\DeleteComment;
use App\Features\Diary\Exceptions\DiaryActionException;
use App\Features\Diary\Queries\DiaryCommentHistory;
use App\Features\Diary\Queries\ShowDiary;
use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\Post\PostAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Diary\StoreCommentRequest;
use App\Models\DiaryComment;
use App\Models\Sticker;
use App\Support\SentOnce;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class DiaryCommentController extends Controller
{
    public function store(StoreCommentRequest $request, int $diary, ShowDiary $query, CreateComment $action, SentOnce $once): RedirectResponse
    {
        $viewer = $this->viewer();

        // Commenting requires viewing the diary, so reuse the visibility/block gate.
        $found = $query($viewer, $diary);
        abort_if($found === null, 404);

        $sticker = $request->sticker();
        $once->write($request, DiaryComment::class, fn (): DiaryComment => $action($viewer, $found, $sticker instanceof Sticker ? $sticker->name : $request->validated('body'), $request->file('images', []), $request->pollDraft(), $sticker));

        return redirect()
            ->route('diary.show', $found)
            ->with('status', __('Comment posted.'));
    }

    /** OpenPNE 3 diaryComment/history. */
    public function history(Request $request, DiaryCommentHistory $query): View|Response
    {
        if (SurfaceResolver::resolve($request, 'diary') === SurfaceResolver::MODERN) {
            return Inertia::render('diary/feed', [
                'variant' => 'commented',
                'searchable' => false,
                'keyword' => '',
                'hasKeyword' => false,
                'diaries' => DiarySerializer::paginator($query->paginateSummaries($this->viewer()), 'commented'),
            ]);
        }

        return view('diary.comment.history', [
            'diaries' => $query->paginate($this->viewer()),
            'pageId' => RouteParityRegistry::bodyId('diary.comment.history'),
        ]);
    }

    public function showDelete(Request $request, DiaryComment $comment): View|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(PostAccess::canDelete($viewer, $comment), 404);

        // Modern confirms delete inline (Radix AlertDialog) — send a Modern viewer back to the diary.
        if (SurfaceResolver::resolve($request, 'diary') === SurfaceResolver::MODERN) {
            return redirect()->route('diary.show', $comment->diary);
        }

        // The confirm keeps the diary owner's context, as the diary pages it sits between do —
        // OpenPNE 3 rendered it with the friend localNav, not the default set.
        $this->markLocalNavSubject($comment->diary->member);

        return view('diary.comment.delete', [
            'comment' => $comment,
            'pageId' => RouteParityRegistry::bodyId('diary.comment.delete.show'),
        ]);
    }

    public function delete(Request $request, DiaryComment $comment, DeleteComment $action): RedirectResponse
    {
        $diary = $comment->diary;

        try {
            $action($this->viewer(), $comment);
        } catch (DiaryActionException) {
            abort(404);
        }

        return redirect()
            ->route('diary.show', $diary)
            ->with('status', __('The comment was deleted.'));
    }
}
