<?php

declare(strict_types=1);

namespace App\Features\Import;

use App\Models\GroupMessageImage;
use App\Models\GroupTopicCommentImage;
use App\Models\GroupTopicImage;
use Illuminate\Database\Eloquent\Model;

enum PostKind: string
{
    case Message = 'message';
    case Topic = 'topic';
    case Comment = 'comment';

    public function table(): string
    {
        return match ($this) {
            self::Message => 'group_messages',
            self::Topic => 'group_topics',
            self::Comment => 'group_topic_comments',
        };
    }

    /** The column of `imported_posts` that names the post. */
    public function column(): string
    {
        return match ($this) {
            self::Message => 'group_message_id',
            self::Topic => 'group_topic_id',
            self::Comment => 'group_topic_comment_id',
        };
    }

    /** @return class-string<Model> the rows that put files on such a post */
    public function images(): string
    {
        return match ($this) {
            self::Message => GroupMessageImage::class,
            self::Topic => GroupTopicImage::class,
            self::Comment => GroupTopicCommentImage::class,
        };
    }

    /** The column of images() that names the post. */
    public function imageKey(): string
    {
        return $this === self::Message ? 'group_message_id' : 'post_id';
    }

    /** What a stored file says it belongs to. */
    public function relatedType(): string
    {
        return match ($this) {
            self::Message => 'groupMessage',
            self::Topic => 'groupTopic',
            self::Comment => 'groupTopicComment',
        };
    }
}
