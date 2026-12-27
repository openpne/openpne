<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

use App\Admin\Content\ContentKind;
use App\Admin\Content\PostReading;
use App\Features\Diary\DiaryAccess;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\Actions\DeleteTimelinePost;
use App\Features\Timeline\TimelineAccess;
use App\Mcp\PostKind;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventSlot;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;

/** One post a proposal is about, of any kind (docs/internals/ai-proposals.md). */
final readonly class ProposedPost
{
    private function __construct(public PostKind $kind, public Model $record) {}

    /** @return class-string<Model> */
    private static function model(PostKind $kind): string
    {
        return match ($kind) {
            PostKind::Diary => Diary::class,
            PostKind::DiaryComment => DiaryComment::class,
            PostKind::TimelinePost => TimelinePost::class,
            PostKind::TalkMessage => GroupMessage::class,
            PostKind::Topic => GroupTopic::class,
            PostKind::TopicComment => GroupTopicComment::class,
            PostKind::Event => GroupEvent::class,
            PostKind::EventComment => GroupEventComment::class,
        };
    }

    /** Null for one that is gone and for one the reader does not see, by the checks of the screens and the reading tools. */
    public static function readableBy(Member $reader, PostKind $kind, int $id): ?self
    {
        $post = $kind->feature()->enabled() ? self::standing($kind, $id) : null;
        $record = $post?->record;
        $on = $record instanceof GroupTopicComment ? $record->topic : ($record instanceof GroupEventComment ? $record->event : $record);

        return match (true) {
            $record instanceof Diary => DiaryAccess::canView($reader, $record),
            $record instanceof DiaryComment => $record->diary !== null && DiaryAccess::canView($reader, $record->diary),
            $record instanceof TimelinePost => TimelineAccess::canViewThread($reader, $record),
            $record instanceof GroupMessage => $record->group !== null && GroupTalkAccess::canView($record->group, $reader),
            $on instanceof GroupTopic => $on->group !== null && GroupTopicAccess::canViewTopic($on, $reader),
            $on instanceof GroupEvent => $on->group !== null && GroupEventAccess::canViewEvent($on, $reader),
            default => false,
        } ? $post : null;
    }

    /** For the administrator who judges a proposal: the post as it is now, whoever may see it. */
    public static function standing(PostKind $kind, int $id): ?self
    {
        $record = self::model($kind)::query()->find($id);

        return $record === null ? null : new self($kind, $record);
    }

    /** Changes with anything a reader of the post sees of its author's, and with its audience; read from the row, so in no reader's language. */
    public function version(): string
    {
        $record = $this->record;
        $columns = ['title', 'name', 'body', 'format', 'visibility', 'sticker_id', 'open_date', 'open_time', 'open_date_comment', 'area', 'application_deadline', 'capacity'];
        $poll = Poll::query()->with('options')->whereMorphedTo('pollable', $record)->first();

        $slots = $record instanceof GroupEvent ? $record->slots()->get()->map(static fn (GroupEventSlot $slot): array => [$slot->name, $slot->capacity])->all() : [];

        return substr(hash('sha256', (string) json_encode([
            array_map(static fn (string $column): ?string => isset($record->getAttributes()[$column]) ? (string) $record->getAttributes()[$column] : null, $columns),
            $record->loadMissing('images')->getRelation('images')->pluck('file_id')->sort()->values()->all(),
            $poll === null ? null : [$poll->question, $poll->options->pluck('label')->all()],
            // Only where there are any, so that the versions of events made before slots stay.
            ...($slots === [] ? [] : [$slots]),
        ])), 0, 16);
    }

    /** @return array{title: string|null, body: string, details: list<array{label: string, text: string}>, pictures: list<string>, files: list<array{name: string, url: string}>} */
    public function reading(): array
    {
        return PostReading::of($this->record);
    }

    /** The passage an AI points at has to be the post's own. */
    public function holds(string $quote): bool
    {
        ['title' => $title, 'body' => $body, 'details' => $details] = $this->reading();

        return array_any([(string) $title, $body, ...array_column($details, 'text')], static fn (string $text): bool => str_contains($text, $quote));
    }

    public function author(): ?Member
    {
        $relation = $this->record instanceof GroupMessage ? 'author' : 'member';

        return $this->record->loadMissing($relation)->getRelation($relation);
    }

    public function group(): ?Group
    {
        $record = $this->record;

        return match (true) {
            $record instanceof GroupMessage, $record instanceof GroupTopic, $record instanceof GroupEvent => $record->group,
            $record instanceof GroupTopicComment => $record->topic?->group,
            $record instanceof GroupEventComment => $record->event?->group,
            default => null,
        };
    }

    /** What the post was written on. */
    public function parent(): ?self
    {
        $record = $this->record;
        [$kind, $parent] = match (true) {
            $record instanceof DiaryComment => [PostKind::Diary, $record->diary],
            $record instanceof TimelinePost => [PostKind::TimelinePost, $record->parent],
            $record instanceof GroupTopicComment => [PostKind::Topic, $record->topic],
            $record instanceof GroupEventComment => [PostKind::Event, $record->event],
            default => [$this->kind, null],
        };

        return $parent === null ? null : new self($kind, $parent);
    }

    public function visibility(): ?Visibility
    {
        $record = $this->record instanceof TimelinePost ? $this->record->parent ?? $this->record : $this->record;

        return match (true) {
            $record instanceof Diary => $record->visibility,
            $record instanceof TimelinePost => $record->audience(),
            default => null,
        };
    }

    /** What others wrote on it, which goes with it. */
    public function answers(): int
    {
        $record = $this->record;

        return match (true) {
            $record instanceof TimelinePost => $record->replies()->count(),
            $record instanceof Diary, $record instanceof GroupTopic, $record instanceof GroupEvent => $record->comments()->count(),
            default => 0,
        };
    }

    /** No authorization: the caller has decided. */
    public function delete(): void
    {
        match ($this->kind) {
            PostKind::TimelinePost => app(DeleteTimelinePost::class)($this->record),
            PostKind::TalkMessage => app(DeleteGroupMessage::class)->purge($this->record),
            PostKind::Diary => ContentKind::Diaries->delete($this->record),
            PostKind::DiaryComment => ContentKind::DiaryComments->delete($this->record),
            PostKind::Topic => ContentKind::Topics->delete($this->record),
            PostKind::TopicComment => ContentKind::TopicComments->delete($this->record),
            PostKind::Event => ContentKind::Events->delete($this->record),
            PostKind::EventComment => ContentKind::EventComments->delete($this->record),
        };
    }
}
