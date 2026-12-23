<?php

namespace App\Features\Diary;

use App\Models\Diary;
use App\Support\BodyRenderer;
use Illuminate\Support\Str;

/** What a diary is called. Its title is optional, so a surface naming one asks here rather than the column (docs/internals/diary.md, "A title is optional"). */
final class DiaryTitle
{
    private const WIDTH = 36;

    /** The title its author gave it, '' for none; one of whitespace alone, which OpenPNE 3 could store, is none. */
    public static function own(Diary $diary): string
    {
        $title = (string) $diary->title;

        return Str::trim($title) === '' ? '' : $title;
    }

    /** Never blank: the title, else the opening of the body, else a stand-in for a body with no words, such as a lone Markdown picture. */
    public static function label(Diary $diary): string
    {
        $title = self::own($diary);
        if ($title !== '') {
            return $title;
        }

        // Trimmed before the cut as well: a body opening on a run of blanks would spend the width on them.
        $opening = Str::trim(BodyRenderer::excerpt(Str::trim((string) $diary->body), $diary->format));

        return $opening === '' ? __('Untitled') : $opening;
    }

    /** The body's opening for a place that also draws label(): '' where the label already is that opening. */
    public static function excerpt(Diary $diary): string
    {
        return self::own($diary) === '' ? '' : BodyRenderer::excerpt($diary->body, $diary->format);
    }

    /**
     * OpenPNE 3 op_diary_get_title_and_count: the label truncated to display width 36 (full-width
     * characters count as two, no ellipsis), then the comment count as " (N)". Callers eager-load
     * the count via withCount('comments'); a missing count renders as 0 rather than triggering a
     * per-row query.
     */
    public static function withCount(Diary $diary): string
    {
        return self::truncate(self::label($diary)).' ('.($diary->comments_count ?? 0).')';
    }

    /** OpenPNE 3 op_diary_url_for_show: the list link carries the comment count, so a new comment makes it an unvisited link again. */
    public static function showUrl(Diary $diary): string
    {
        $count = $diary->comments_count ?? 0;

        return route('diary.show', $count > 0 ? [$diary, 'comment_count' => $count] : $diary);
    }

    private static function truncate(string $title): string
    {
        return mb_strimwidth($title, 0, self::WIDTH, '');
    }
}
