<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Support\Feature;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What kind of post one is, where it is stored, and what hangs on it. The AI tools name them in {@see \App\Mcp\PostKind}. */
enum PostKind
{
    case Diary;
    case DiaryComment;
    case Topic;
    case TopicComment;
    case Event;
    case EventComment;
    case Timeline;
    case Talk;
    case Message;

    /** @return class-string<Post> */
    public function model(): string
    {
        return match ($this) {
            self::Diary => Diary::class,
            self::DiaryComment => DiaryComment::class,
            self::Topic => GroupTopic::class,
            self::TopicComment => GroupTopicComment::class,
            self::Event => GroupEvent::class,
            self::EventComment => GroupEventComment::class,
            self::Timeline => TimelinePost::class,
            self::Talk => GroupMessage::class,
            self::Message => DirectMessage::class,
        };
    }

    /** The column that names the post a comment or a reply is under. */
    public function parentColumn(): ?string
    {
        return match ($this) {
            self::DiaryComment => 'diary_id',
            self::TopicComment => 'group_topic_id',
            self::EventComment => 'group_event_id',
            self::Timeline => 'in_reply_to_id',
            default => null,
        };
    }

    /** The kind a comment hangs on; a reply hangs on a post of its own kind. */
    public function parent(): ?self
    {
        return match ($this) {
            self::DiaryComment => self::Diary,
            self::TopicComment => self::Topic,
            self::EventComment => self::Event,
            self::Timeline => self::Timeline,
            default => null,
        };
    }

    /** The relation that leads from a comment or a reply to the post it is under. */
    public function up(): ?string
    {
        return match ($this) {
            self::DiaryComment => 'diary',
            self::TopicComment => 'topic',
            self::EventComment => 'event',
            self::Timeline => 'parent',
            default => null,
        };
    }

    public function audience(): Audience
    {
        return match ($this) {
            self::Diary, self::DiaryComment, self::Timeline => Audience::Author,
            self::Topic, self::TopicComment, self::Event, self::EventComment, self::Talk => Audience::Group,
            self::Message => Audience::Correspondents,
        };
    }

    public function feature(): Feature
    {
        return match ($this) {
            self::Diary, self::DiaryComment => Feature::Diary,
            self::Topic, self::TopicComment => Feature::GroupTopic,
            self::Event, self::EventComment => Feature::GroupEvent,
            self::Timeline => Feature::Timeline,
            self::Talk => Feature::GroupTalk,
            self::Message => Feature::DirectMessage,
        };
    }

    /** The kinds that hang on this one. */
    public function comments(): ?self
    {
        return match ($this) {
            self::Diary => self::DiaryComment,
            self::Topic => self::TopicComment,
            self::Event => self::EventComment,
            self::Timeline => self::Timeline,
            default => null,
        };
    }

    public function isComment(): bool
    {
        return in_array($this, [self::DiaryComment, self::TopicComment, self::EventComment], true);
    }

    /** The name stored for this kind in reactions, polls and files. */
    public function alias(): string
    {
        return (new ($this->model()))->getMorphClass();
    }

    /** The rows of this kind for a query without models. */
    public function rows(): Builder
    {
        return DB::table((new ($this->model()))->getTable());
    }

    /**
     * The pictures and files of these posts.
     *
     * @param  list<int>  $ids
     */
    public function files(array $ids): Builder
    {
        $images = (new ($this->model()))->images();

        return DB::table($images->getRelated()->getTable())->whereIntegerInRaw($images->getForeignKeyName(), $ids);
    }
}
