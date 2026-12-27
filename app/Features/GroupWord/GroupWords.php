<?php

declare(strict_types=1);

namespace App\Features\GroupWord;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupWord;
use App\Models\Member;
use App\Support\ChatPreview;
use App\Support\Database\SearchCollation;

/** The words of a group, as its talk and its own page read them. Whoever may read the talk may read them. */
final class GroupWords
{
    public const MOST = 500;

    /** How many of the first messages with a word are offered to pick from. */
    private const OFFERED = 3;

    /** @return list<array<string, mixed>> in the order the words were born */
    public static function of(Group $group, Member $viewer): array
    {
        $joined = $viewer->groupMemberships()->where('group_id', $group->getKey())->first()?->created_at;

        return GroupWord::query()->whereBelongsTo($group)
            ->with(['firstSaid.author.avatar.file', 'firstSaid.images.file'])
            ->limit(self::MOST)->get()
            ->sortBy(fn (GroupWord $word): array => [($word->firstSaid ?? $word)->created_at->getTimestamp(), $word->getKey()])
            ->map(fn (GroupWord $word): array => [
                'id' => $word->getKey(),
                'word' => $word->word,
                'meaning' => $word->meaning,
                'since' => ($word->firstSaid ?? $word)->created_at->toIso8601String(),
                'before' => $joined === null || ($word->firstSaid ?? $word)->created_at < $joined,
                'first' => $word->firstSaid === null ? null : self::message($word->firstSaid),
            ])->values()->all();
    }

    /** @return array{count: int, first: list<array<string, mixed>>} the oldest messages that hold the word */
    public static function said(Group $group, string $word): array
    {
        $messages = SearchCollation::whereContains(GroupMessage::query()->whereBelongsTo($group), 'body', $word);

        return [
            'count' => (clone $messages)->count(),
            'first' => $messages->with(['author.avatar.file', 'images.file'])
                ->orderBy('created_at')->orderBy('id')->limit(self::OFFERED)->get()
                ->map(self::message(...))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private static function message(GroupMessage $message): array
    {
        $picture = PostAttachments::partition($message->images)['images']->first();

        return [
            'id' => $message->getKey(),
            'at' => $message->created_at->toIso8601String(),
            'author' => $message->author === null ? null : MemberRefSerializer::ref($message->author),
            'excerpt' => ChatPreview::lineOrImages([(string) $message->body], $picture !== null),
            'picture' => $picture === null ? null : ['id' => $picture->getKey(), 'url' => $picture->file?->url() ?? '', ...ImageLadder::of($picture->file)],
        ];
    }
}
