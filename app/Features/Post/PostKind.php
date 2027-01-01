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

/**
 * What kind of post one is, where it is stored, what hangs on it and where it is read. The value is the name stored for it in
 * reactions, polls and files; the AI tools name them in {@see \App\Mcp\PostKind}.
 */
enum PostKind: string
{
    case Diary = 'diary';
    case DiaryComment = 'diaryComment';
    case Topic = 'groupTopic';
    case TopicComment = 'groupTopicComment';
    case Event = 'groupEvent';
    case EventComment = 'groupEventComment';
    case Timeline = 'timelinePost';
    case Talk = 'groupMessage';
    case Message = 'directMessage';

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

    /**
     * The path, the start of the names and the parameter of the routes a post of this kind is reacted at; null for a message,
     * which takes no reaction.
     *
     * @return array{string, string, string}|null
     */
    public function reactionRoutes(): ?array
    {
        return match ($this) {
            self::Diary => ['/diary/{diary}', 'diary', 'diary'],
            self::DiaryComment => ['/diary/comment/{comment}', 'diary.comment', 'comment'],
            self::Topic => ['/topics/{topic}', 'group.topics', 'topic'],
            self::TopicComment => ['/topics/comments/{comment}', 'group.topics.comment', 'comment'],
            self::Event => ['/events/{event}', 'group.events', 'event'],
            self::EventComment => ['/events/comments/{comment}', 'group.events.comment', 'comment'],
            self::Timeline => ['/timeline/{timelinePost}', 'timeline', 'timelinePost'],
            self::Talk => ['/groups/{group}/talk/messages/{message}', 'group.talk', 'message'],
            self::Message => null,
        };
    }

    /**
     * The name of the route a post of this kind is read at, and of its parameter; a comment is read at the post it is under.
     *
     * @return array{string, string}
     */
    public function page(): array
    {
        return match ($this) {
            self::Diary, self::DiaryComment => ['diary.show', 'diary'],
            self::Topic, self::TopicComment => ['group.topics.show', 'topic'],
            self::Event, self::EventComment => ['group.events.show', 'event'],
            self::Timeline => ['timeline.show', 'timelinePost'],
            self::Talk => ['group.talk.show', 'group'],
            self::Message => ['message.show', 'message'],
        };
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
