<?php

declare(strict_types=1);

namespace App\Features\AdminOperations\Actions;

use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\AdminOperation;
use App\Models\Member;
use App\Support\SecurityLog;

/**
 * Called after the operation is durable. It then no longer matters to the caller whether the record
 * could be written, so a failure is reported, not thrown (docs/internals/administrators.md, "Operation history").
 * Log a security event of the operation's own after this call, in a rescue(): the operation stands, and with no log
 * writable at all even a rescued failure throws, as reporting it does.
 */
class RecordAdminOperation
{
    /**
     * @param  Member|null  $actor  null from the command line
     * @param  int|null  $memberId  the member operated on, or the author of the content
     * @param  array<string, mixed>  $details  never the text of what was deleted, a setting's value or an email address
     */
    public function __invoke(
        AdminOperationType $type,
        ?Member $actor,
        ?int $memberId = null,
        ?AdminOperationSubject $subject = null,
        ?int $subjectId = null,
        array $details = [],
    ): void {
        rescue(fn () => AdminOperation::create([
            'actor_id' => $actor?->getKey(),
            'operation' => $type,
            'member_id' => $memberId,
            'subject' => $subject,
            'subject_id' => $subjectId,
            'details' => $details === [] ? null : $details,
        ]));

        if (! $type->hasOwnSecurityEvent()) {
            rescue(fn () => SecurityLog::event('admin.operation', [
                'operation' => $type->value,
                'actor' => $actor === null ? 'cli' : (int) $actor->getKey(),
                'member_id' => $memberId,
                'subject' => $subject?->value,
                'subject_id' => $subjectId,
                'screen' => $details['screen'] ?? null,
                'items' => isset($details['items']) ? implode(' ', $details['items']) : null,
                'count' => $details['count'] ?? null,
            ]));
        }
    }
}
