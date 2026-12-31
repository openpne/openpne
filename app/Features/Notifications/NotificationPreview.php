<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\Diary\DiaryAccess;
use App\Features\Diary\DiaryTitle;
use App\Features\GroupEvent\EventArrangementChange;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\TimelineAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Todo;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupEvent\EventPlaceGivenNotification;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\BodyRenderer;
use App\Support\BodyText;
use App\Support\ChatPreview;
use App\Support\LocalizedDate;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;

/**
 * What a row is about, read from its ids whenever it is shown or sent, so content the recipient can no
 * longer read — deleted, or hidden from them since the row was written — has no excerpt rather than a
 * stale copy (docs/internals/notifications.md, "What a row quotes").
 */
final readonly class NotificationPreview
{
    /** Display columns that fit one line of a feed row on a narrow phone. */
    private const PHONE_LINE_WIDTH = 28;

    private function __construct(
        /** Null when the row is about no group, or about one that is gone. */
        public ?string $groupName,
        /** Held only where the recipient may read it. */
        private ?Model $content,
        /** Set on a row about when or where the event is held, which quotes that in place of its text. */
        private ?EventArrangementChange $change,
        /** The slot the recipient got a place in, on a row about that. */
        private ?string $slot = null,
    ) {}

    /** One line, or a title and a line below it. Drawn on demand: a Markdown body is parsed for it. */
    public function excerpt(): ?string
    {
        return match (true) {
            $this->content === null => null,
            $this->change !== null && $this->content instanceof GroupEvent => self::arrangementsOf($this->content, $this->change, $this->slot),
            default => self::excerptOf($this->content),
        };
    }

    /** @param array<string, mixed> $data */
    public static function for(array $data, Member $recipient): self
    {
        return self::forMany([$data], $recipient)[0];
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, array<string, mixed>>  $rows  each row's data
     * @return array<TKey, self> under the same keys, for a number of queries that does not grow with the rows
     */
    public static function forMany(array $rows, Member $recipient): array
    {
        $contents = array_filter(array_map(self::contentOf(...), $rows));
        $ids = [];
        foreach ($contents as [$class, $id]) {
            $ids[$class][$id] = $id;
        }

        $records = [];
        foreach ($ids as $class => $wanted) {
            $records[$class] = self::load($class, $wanted, $recipient);
        }

        // A single row asks each rule's own query. A memo filled during a send would outlive it in the
        // process, and the next delivery's re-check has to read afresh.
        if (count($rows) > 1) {
            self::warmRelations($records, $recipient);
        }

        $groupIds = array_filter(array_map(static fn (array $data): ?int => self::id($data, 'group_id'), $rows));
        $groups = $groupIds === [] ? new Collection : Group::findMany(array_unique($groupIds))->keyBy(static fn (Group $group): int => (int) $group->getKey());

        $found = [];
        foreach ($contents as $key => [$class, $id]) {
            $found[$key] = $records[$class]->get($id);
        }

        // A comment deleted since leaves the topic or event its row opens, which still tells the group.
        $orphans = array_diff_key($rows, array_filter($found));
        $topics = self::boards(GroupTopic::class, 'topic_id', $orphans);
        $events = self::boards(GroupEvent::class, 'event_id', $orphans);

        $given = array_filter($rows, static fn (array $data): bool => ($data['kind'] ?? null) === EventPlaceGivenNotification::KIND);
        $slots = $given === [] ? [] : EventSlots::namesOf($recipient, array_filter(array_map(static fn (array $data): ?int => self::id($data, 'event_id'), $given)));

        $out = [];
        foreach ($rows as $key => $data) {
            $record = $found[$key] ?? null;
            $group = ($record === null ? null : self::groupOf($record))
                ?? $groups->get(self::id($data, 'group_id'))
                ?? $topics->get(self::id($data, 'topic_id'))?->group
                ?? $events->get(self::id($data, 'event_id'))?->group;

            $out[$key] = new self(
                // Any member may read a group's own page, so its name needs no check a board's content does.
                groupName: $group?->name,
                content: $record !== null && self::canView($record, $recipient) ? $record : null,
                change: self::changeOf($data, $record),
                slot: $record instanceof GroupEvent && ($data['kind'] ?? null) === EventPlaceGivenNotification::KIND ? $slots[$record->getKey()] ?? null : null,
            );
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{class-string<Model>, int}|null
     */
    private static function contentOf(array $data): ?array
    {
        [$class, $key] = match ($data['kind'] ?? null) {
            'diary_posted' => [Diary::class, 'diary_id'],
            'diary_commented' => [DiaryComment::class, 'comment_id'],
            'direct_message_received' => [DirectMessage::class, 'direct_message_id'],
            'group_talk_mention', 'group_talk_new_message' => [GroupMessage::class, 'message_id'],
            'group_topic_posted' => [GroupTopic::class, 'topic_id'],
            'group_event_posted', EventArrangementsChangedNotification::KIND, EventParticipationNotification::KIND, EventPlaceGivenNotification::KIND => [GroupEvent::class, 'event_id'],
            'group_topic_commented' => [GroupTopicComment::class, 'comment_id'],
            'group_event_commented' => [GroupEventComment::class, 'comment_id'],
            'timeline_posted', 'timeline_mentioned', 'timeline_replied' => [TimelinePost::class, 'post_id'],
            PutInChargeNotification::KIND => [Todo::class, 'todo_id'],
            ReactionReceivedNotification::KIND => [match ($data['reactable_type'] ?? null) {
                'timelinePost' => TimelinePost::class,
                'diary' => Diary::class,
                'diaryComment' => DiaryComment::class,
                'groupTopic' => GroupTopic::class,
                'groupTopicComment' => GroupTopicComment::class,
                'groupEvent' => GroupEvent::class,
                'groupEventComment' => GroupEventComment::class,
                'groupMessage' => GroupMessage::class,
                default => null,
            }, 'reactable_id'],
            default => [null, ''],
        };
        $id = self::id($data, $key);

        return $class === null || $id === null ? null : [$class, $id];
    }

    /**
     * @template TBoard of GroupTopic|GroupEvent
     *
     * @param  class-string<TBoard>  $class
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return Collection<int, TBoard> keyed by id
     */
    private static function boards(string $class, string $key, array $rows): Collection
    {
        $ids = array_filter(array_map(static fn (array $data): ?int => self::id($data, $key), $rows));

        return $ids === [] ? new Collection : $class::with('group')->findMany(array_unique($ids))->keyBy(static fn (GroupTopic|GroupEvent $board): int => (int) $board->getKey());
    }

    /** @param array<string, mixed> $data */
    public static function id(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<int, int>  $ids
     * @return Collection<int, Model> keyed by id
     */
    private static function load(string $class, array $ids, Member $recipient): Collection
    {
        $query = match ($class) {
            Diary::class => Diary::with('member'),
            DiaryComment::class => DiaryComment::with('diary.member')->withExists(['pictures', 'images']),
            // The receipt is the access rule here, so a message without one is never read.
            DirectMessage::class => DirectMessage::query()
                ->whereIn('id', DirectMessageRecipient::query()->ofDelivered()->recipientLive()
                    ->where('recipient_id', $recipient->getKey())->select('direct_message_id'))
                ->withExists(['pictures', 'files']),
            GroupMessage::class => GroupMessage::with('group')->withExists(['pictures', 'images']),
            GroupTopic::class => GroupTopic::with('group'),
            GroupEvent::class => GroupEvent::with('group'),
            GroupTopicComment::class => GroupTopicComment::with('topic.group')->withExists(['pictures', 'images']),
            GroupEventComment::class => GroupEventComment::with('event.group')->withExists(['pictures', 'images']),
            Todo::class => Todo::with('list.group'),
            TimelinePost::class => TimelinePost::with(['member', 'parent.member'])->withExists(['pictures', 'images']),
        };

        return $query->findMany($ids)->keyBy(static fn (Model $record): int => (int) $record->getKey());
    }

    /** @param array<class-string<Model>, Collection<int, Model>> $records */
    private static function warmRelations(array $records, Member $recipient): void
    {
        $owners = [];
        $groups = [];
        foreach ($records as $ofClass) {
            foreach ($ofClass as $record) {
                $owners[] = self::audienceOf($record)?->member_id;
                $groups[] = self::groupOf($record)?->getKey();
            }
        }

        $relations = app(ViewerRelations::class);
        $relations->warmBlocks($recipient, $owners);
        $relations->warmFriends($recipient, $owners);
        $relations->warmRoles($recipient, $groups);
    }

    /** The diary or post whose author decides who reads this, a comment and a reply being read under theirs. */
    private static function audienceOf(Model $record): Diary|TimelinePost|null
    {
        return match (true) {
            $record instanceof Diary => $record,
            $record instanceof DiaryComment => $record->diary,
            $record instanceof TimelinePost => $record->in_reply_to_id === null ? $record : $record->parent,
            default => null,
        };
    }

    private static function groupOf(Model $record): ?Group
    {
        return match (true) {
            $record instanceof GroupMessage, $record instanceof GroupTopic, $record instanceof GroupEvent => $record->group,
            $record instanceof GroupTopicComment => $record->topic?->group,
            $record instanceof GroupEventComment => $record->event?->group,
            $record instanceof Todo => $record->list?->group,
            default => null,
        };
    }

    private static function canView(Model $record, Member $recipient): bool
    {
        if ($record instanceof DirectMessage) {
            return true;
        }

        $audience = self::audienceOf($record);
        if ($audience !== null) {
            return $audience instanceof Diary ? DiaryAccess::canView($recipient, $audience) : TimelineAccess::canView($recipient, $audience);
        }

        $group = self::groupOf($record);

        return $group !== null && match (true) {
            $record instanceof GroupMessage => GroupTalkAccess::canView($group, $recipient),
            $record instanceof GroupTopic, $record instanceof GroupTopicComment => GroupTopicAccess::canViewBoard($group, $recipient),
            $record instanceof GroupEvent, $record instanceof GroupEventComment => GroupEventAccess::canViewBoard($group, $recipient),
            $record instanceof Todo => GroupTodoAccess::canUse($group, $recipient),
            default => false,
        };
    }

    private static function excerptOf(Model $record): ?string
    {
        return match (true) {
            $record instanceof Diary => self::titled(DiaryTitle::own($record), BodyRenderer::excerpt($record->body, $record->format)),
            $record instanceof GroupTopic, $record instanceof GroupEvent => self::titled($record->name, BodyRenderer::excerpt($record->body, $record->format)),
            $record instanceof Todo => self::todo($record),
            $record instanceof DirectMessage => self::plain($record->body, $record->pictures_exists, $record->files_exists, $record->subject),
            default => self::plain($record->body, $record->pictures_exists, $record->images_exists),
        };
    }

    /** @param array<string, mixed> $data */
    private static function changeOf(array $data, ?Model $record): ?EventArrangementChange
    {
        if (($data['kind'] ?? null) === EventPlaceGivenNotification::KIND) {
            // When and where to be, for one who is in now. No place is no news to them, unlike to one told that it changed.
            return $record instanceof GroupEvent && $record->area === '' ? EventArrangementChange::Date : EventArrangementChange::DateAndPlace;
        }
        if (($data['kind'] ?? null) !== EventArrangementsChangedNotification::KIND) {
            return null;
        }

        $reason = $data['reason'] ?? null;

        return (is_string($reason) ? EventArrangementChange::tryFrom($reason) : null) ?? EventArrangementChange::DateAndPlace;
    }

    /** What changed goes last, so each line above it is cut to one line on a phone and cannot push it out. */
    private static function arrangementsOf(GroupEvent $event, EventArrangementChange $change, ?string $slot): string
    {
        $arrangements = EventArrangements::of($event);
        $date = $arrangements->dateLine(App::getLocale()).($slot === null ? '' : ' '.$slot);
        $place = $arrangements->area === '' ? __('No place is set.') : BodyText::truncateToRows($arrangements->area);
        $oneLine = static fn (string $text): string => mb_strimwidth($text, 0, self::PHONE_LINE_WIDTH, '…');

        return implode("\n", [$oneLine(BodyText::truncateToRows($event->name)), ...match ($change) {
            EventArrangementChange::Date => [BodyText::truncateToRows($date)],
            EventArrangementChange::Place => [$place],
            EventArrangementChange::DateAndPlace => [$oneLine($date), $place],
        }]);
    }

    /** The deadline has the third line of a row, so the title gets two of a phone's. */
    private static function todo(Todo $todo): string
    {
        $title = mb_strimwidth(BodyText::truncateToRows($todo->title), 0, 2 * self::PHONE_LINE_WIDTH, '…');

        return $todo->due_date === null ? $title : $title."\n".__('Due: :date', ['date' => LocalizedDate::date($todo->due_date)]);
    }

    private static function titled(?string $title, string $excerpt): ?string
    {
        $lines = array_filter([BodyText::truncateToRows($title), $excerpt], static fn (string $line): bool => $line !== '');

        return $lines === [] ? null : implode("\n", $lines);
    }

    private static function plain(?string $body, bool $hasPictures, bool $hasFiles, ?string $fallback = null): ?string
    {
        $line = ChatPreview::lineOrImages([BodyText::excerpt($body), (string) $fallback], $hasPictures, $hasFiles);

        return $line === '' ? null : $line;
    }
}
