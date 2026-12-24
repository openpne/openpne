<?php

declare(strict_types=1);

namespace App\Admin\Content;

use App\Features\Diary\Actions\DeleteComment;
use App\Features\Diary\Actions\DeleteDiary;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\DeleteEventComment;
use App\Features\GroupEvent\Actions\RemoveParticipant;
use App\Features\GroupTopic\Actions\DeleteTopic;
use App\Features\GroupTopic\Actions\DeleteTopicComment;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use Illuminate\Database\Eloquent\Model;

/** What members wrote, one tab each, and who takes part in an event. The values are in addresses. */
enum ContentKind: string
{
    case Diaries = 'diaries';
    case DiaryComments = 'diary-comments';
    case Topics = 'topics';
    case TopicComments = 'topic-comments';
    case Events = 'events';
    case EventComments = 'event-comments';
    case Participants = 'participants';

    public function label(): string
    {
        return match ($this) {
            self::Diaries => __('%Diaries%'),
            self::DiaryComments => __('%Diary% Comments'),
            self::Topics => __('%Topics%'),
            self::TopicComments => __('%Topic% Comments'),
            self::Events => __('Events'),
            self::EventComments => __('Event Comments'),
            self::Participants => __('Event Participants'),
        };
    }

    /** @return class-string<Model> */
    public function model(): string
    {
        return match ($this) {
            self::Diaries => Diary::class,
            self::DiaryComments => DiaryComment::class,
            self::Topics => GroupTopic::class,
            self::TopicComments => GroupTopicComment::class,
            self::Events => GroupEvent::class,
            self::EventComments => GroupEventComment::class,
            self::Participants => GroupEventMember::class,
        };
    }

    /** What a row of this kind belongs to, for the kinds that hang on a post; also the name of the relation to it. */
    public function parent(): ?self
    {
        return match ($this) {
            self::DiaryComments => self::Diaries,
            self::TopicComments => self::Topics,
            self::EventComments, self::Participants => self::Events,
            default => null,
        };
    }

    /** The realm's gate authorizes, so the author-less core of each is called; it takes the pictures along. */
    public function delete(Model $record): void
    {
        match (true) {
            $record instanceof Diary => app(DeleteDiary::class)->purge($record),
            $record instanceof DiaryComment => app(DeleteComment::class)->purge($record),
            $record instanceof GroupTopic => app(DeleteTopic::class)->purge($record),
            $record instanceof GroupTopicComment => app(DeleteTopicComment::class)->purge($record),
            $record instanceof GroupEvent => app(DeleteEvent::class)->purge($record),
            $record instanceof GroupEventComment => app(DeleteEventComment::class)->purge($record),
            $record instanceof GroupEventMember => app(RemoveParticipant::class)($record),
        };
    }
}
