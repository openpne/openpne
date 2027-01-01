<?php

namespace App\Features\Diary;

use App\Compat\RouteParityRegistry;
use App\Features\Diary\Queries\DiaryCommentHistory;
use App\Features\Diary\Serializers\DiarySerializer;
use App\Http\Controllers\Controller;
use App\Models\DiaryComment;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class DiaryCommentController extends Controller
{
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
}
