<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Requests\Concerns\MentionRules;
use App\Jobs\SyncLinkCard;
use App\Models\GroupMessage;
use App\Models\TimelinePost;
use Illuminate\Support\Str;

/** The one place an edited body is stored, so that a changed one is always marked and its card always read again. */
final class EditedBody
{
    /** Call inside the write's transaction, with the record read under its lock. */
    public static function write(TimelinePost|GroupMessage $record, string $body): void
    {
        // An imported body may hold CRLF or outer spaces that every form post drops, which nobody edited.
        if (Str::trim(MentionRules::normalizeNewlines((string) $record->body)) !== $body) {
            $record->edited_at = now();
        }

        $record->body = $body;
        $record->clearLinkCardIfBodyChanged();
        $bodyChanged = $record->isDirty('body');
        $record->save();

        if ($bodyChanged) {
            SyncLinkCard::for($record);
        }
    }
}
