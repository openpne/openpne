<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\GroupTalk\Queries\TalkSampleDigest;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Post\PostAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\ChatPreview;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The messages of a year's talk worth coming back to, for {@see YearReview}: a picture, or something that was answered. Of the
 * rooms every member may read alone ({@see PostAccess::canViewBoard()}), as on the front page.
 */
final class TalkMoments
{
    /** Of so many people. One answer is how most talk goes on. */
    private const ANSWERED = 2;

    /** What follows a message this soon is taken for an answer to it where nothing names it. */
    private const FOLLOWS_WITHIN_MINUTES = 30;

    private const FOLLOWING = 2;

    private const FOLLOWING_KEPT = 6;

    /** A payload bound; the page clips to its lines. */
    private const TEXT_WIDTH = 400;

    public function __construct(private readonly TalkSampleDigest $talk) {}

    public static function alias(): string
    {
        return (new GroupMessage)->getMorphClass();
    }

    /** @return Builder<GroupMessage> with words or a picture, and no sticker */
    public function readableByEveryMember(): Builder
    {
        return self::inOpenRooms()
            ->whereNull('group_messages.sticker')
            ->whereNull('group_messages.sticker_id')
            ->where(fn (Builder $q) => $q->where('group_messages.body', '<>', '')->orWhereHas('pictures'));
    }

    /** @return Builder<GroupMessage> */
    public static function inOpenRooms(): Builder
    {
        return GroupMessage::query()->whereIn('group_messages.group_id', Group::query()->select('id')->where('topic_read_access', TopicReadAccess::Everyone->value));
    }

    /**
     * Every member's best first, as {@see YearReview} ranks posts.
     *
     * @param  callable(QueryBuilder, string): QueryBuilder  $willing  narrows to the authors in the column named; asked of the ranked, since asked of every message it takes most of the time
     * @return Collection<int, object{id: int, member_id: int, pictures_count: int, answers: int, in_reply_to_id: int|null, told_on: string}>
     */
    public function best(callable $willing, CarbonImmutable $from, CarbonImmutable $until, int $perMember, int $limit): Collection
    {
        $since = fn ($query, string $column) => $query->where($column, '>=', $from)->where($column, '<', $until);
        // Gathered from what is said of a message rather than asked of each: most of a busy year's talk has neither. Who answered
        // is counted, not how often, and not the author.
        $marks = $since(DB::table('group_messages as replies')->join('group_messages as answered', 'answered.id', '=', 'replies.in_reply_to_id'), 'answered.created_at')
            ->whereColumn('replies.member_id', '<>', 'answered.member_id')
            ->select(['answered.id as message_id', 'replies.member_id as answerer'])
            ->selectRaw('0 as pictures')
            ->unionAll($since(GroupMessage::query()->whereHas('pictures')->toBase(), 'group_messages.created_at')
                ->select('group_messages.id')
                ->selectRaw('null, 1'));
        // A unit switched off scores nothing, as it shows nowhere.
        if (Feature::Reactions->enabled()) {
            $marks->unionAll($since(DB::table('reactions')->join('group_messages as reacted', 'reacted.id', '=', 'reactions.reactable_id'), 'reacted.created_at')
                ->where('reactions.reactable_type', self::alias())
                ->whereColumn('reactions.member_id', '<>', 'reacted.member_id')
                ->select(['reacted.id', 'reactions.member_id'])
                ->selectRaw('0'));
        }
        $marked = DB::query()->fromSub($marks, 'marks')
            ->select('message_id')
            ->selectRaw('count(distinct answerer) as answers, sum(pictures) as pictures_count')
            ->groupBy('message_id')
            ->havingRaw('sum(pictures) > 0')
            ->orHavingRaw('count(distinct answerer) >= ?', [self::ANSWERED]);

        $counted = $since($this->readableByEveryMember(), 'group_messages.created_at')
            ->joinSub($marked, 'marked', 'marked.message_id', '=', 'group_messages.id')
            ->select(['group_messages.id', 'group_messages.member_id', 'marked.pictures_count', 'group_messages.in_reply_to_id', 'group_messages.created_at as told_on', 'marked.answers'])
            ->selectRaw('row_number() over (partition by group_messages.member_id order by case when marked.pictures_count > 0 then 1 else 0 end desc, marked.answers desc, group_messages.created_at desc, group_messages.id desc) as turn');

        return $willing(DB::query()->fromSub($counted, 'moments'), 'moments.member_id')
            ->where('turn', '<=', $perMember)
            ->orderBy('turn')
            ->orderByRaw('case when pictures_count > 0 then 1 else 0 end desc')
            ->orderByDesc('answers')
            ->orderByDesc('told_on')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * What a message without a picture is read with: the one it answers, and what was said to it. More than is shown, so that
     * an answer left out for a reader has another in its place.
     *
     * @param  list<int>  $ids
     * @param  callable(Builder<GroupMessage>, string): Builder<GroupMessage>  $willing  as for {@see best}
     * @return array<int, list<int>> by the message, in the order said
     */
    public function around(array $ids, callable $willing): array
    {
        $said = fn (): Builder => $willing($this->readableByEveryMember(), 'group_messages.member_id')
            ->where('group_messages.body', '<>', '')
            ->orderBy('group_messages.created_at')
            ->orderBy('group_messages.id');
        // Of any kind, so that a message whose answers may not be shown is not taken for one nobody answered.
        $answered = GroupMessage::query()->whereIn('in_reply_to_id', $ids)->pluck('in_reply_to_id', 'id');
        $answers = $said()->whereKey($answered->keys()->all())->pluck('group_messages.id')->groupBy(fn (int $id): int => (int) $answered[$id]);
        $answered = $answered->flip();

        $around = [];
        foreach (GroupMessage::query()->whereKey($ids)->whereDoesntHave('pictures')->get() as $message) {
            $after = $answered->has($message->getKey())
                ? ($answers[$message->getKey()] ?? new Collection)->take(self::FOLLOWING_KEPT)->all()
                : $said()->where('group_messages.group_id', $message->group_id)
                    ->where('group_messages.created_at', '>=', $message->created_at)
                    ->where('group_messages.created_at', '<', $message->created_at->toImmutable()->addMinutes(self::FOLLOWS_WITHIN_MINUTES))
                    // What answers another is no answer to this.
                    ->whereNull('group_messages.in_reply_to_id')
                    ->whereKeyNot($message->getKey())
                    ->limit(self::FOLLOWING_KEPT)
                    ->pluck('group_messages.id')
                    ->all();
            $around[(int) $message->getKey()] = array_values(array_unique(array_map(intval(...), array_filter([$message->in_reply_to_id, ...$after]))));
        }

        return $around;
    }

    /**
     * @param  list<int>  $ids  such as the viewer may be shown
     * @return Collection<int, GroupMessage> by id
     */
    public function read(array $ids): Collection
    {
        return $ids === [] ? new Collection : GroupMessage::query()->with(['group.image', 'author.avatar.file', 'images.file'])->findMany($ids)->keyBy('id');
    }

    /**
     * In the shape of a story of another kind, and with what it is read with.
     *
     * @param  list<GroupMessage>  $around
     */
    public function story(Member $viewer, GroupMessage $message, array $around): array
    {
        $images = $this->talk->imagesOf($viewer, $message);
        [$before, $after] = (new Collection($around))->partition(fn (GroupMessage $line): bool => (int) $line->getKey() === (int) $message->in_reply_to_id);
        $lines = $before->concat($after->take(self::FOLLOWING))->map(fn (GroupMessage $line): array => [
            'id' => (int) $line->getKey(),
            'author' => MemberRefSerializer::ref($line->author),
            'text' => self::text($line),
            'before' => (int) $line->getKey() === (int) $message->in_reply_to_id,
        ])->values()->all();

        return [
            'kind' => 'talk',
            'id' => (int) $message->getKey(),
            'href' => "/groups/{$message->group_id}/talk?m={$message->getKey()}",
            'headline' => self::text($message),
            // Pictures alone: the headline only names the link.
            'wordless' => $images !== [] && Str::trim((string) $message->body) === '',
            'dek' => '',
            'author' => MemberRefSerializer::ref($message->author),
            'group' => ['id' => (int) $message->group_id, 'name' => $message->group->name],
            'createdAt' => $message->created_at->toIso8601String(),
            'commentCount' => 0,
            'image' => $images[0] ?? null,
            'images' => $images,
            'lines' => $lines,
        ];
    }

    public static function text(GroupMessage $message): string
    {
        $text = Str::squish((string) $message->body);

        return $text !== '' ? Str::limit($text, self::TEXT_WIDTH, '…') : ChatPreview::imagesLine($message->images->isNotEmpty());
    }
}
