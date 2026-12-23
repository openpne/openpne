<?php

declare(strict_types=1);

namespace App\Features\Timeline\Actions;

use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\TimelinePost;

/**
 * A mention already stored was checked when it was written, so an edit keeps it while its text stands,
 * whatever the member has since been renamed to; only a new one meets today's rules
 * (docs/internals/timeline.md, "Editing").
 */
class ResolveEditedMentions
{
    public function __construct(private readonly ResolveMentions $resolve) {}

    /**
     * Call first in the write's transaction, before the record's own lock: a withdrawal takes its
     * member row and then what the member wrote (docs/internals/timeline.md, "Reactions").
     *
     * @param  list<array{member_id: int, offset: int, length: int}>  $payload
     */
    public function holdMembers(array $payload): void
    {
        if ($payload !== []) {
            Member::query()->whereIn('id', array_column($payload, 'member_id'))->orderBy('id')->sharedLock()->pluck('id');
        }
    }

    /**
     * @param  TimelinePost|GroupMessage  $stored  read under its lock and not yet changed
     * @param  list<array{member_id: int, offset: int, length: int}>  $payload
     * @return list<array{member_id: int, offset: int, length: int}> ascending by offset, non-overlapping
     */
    public function __invoke(Member $author, TimelinePost|GroupMessage $stored, string $body, array $payload, ?Group $group = null): array
    {
        $standing = [];
        foreach ($stored->mentions as $mention) {
            $standing[(int) $mention->member_id][] = mb_substr($stored->body, (int) $mention->offset, (int) $mention->length);
        }

        return ($this->resolve)($author, $body, $payload, $group, $standing);
    }

    /** @param  list<array{member_id: int, offset: int, length: int}>  $resolved */
    public function differ(TimelinePost|GroupMessage $stored, array $resolved): bool
    {
        return $resolved !== $stored->mentions->map(fn ($mention): array => [
            'member_id' => (int) $mention->member_id,
            'offset' => (int) $mention->offset,
            'length' => (int) $mention->length,
        ])->values()->all();
    }
}
