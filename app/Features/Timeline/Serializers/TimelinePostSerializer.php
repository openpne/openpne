<?php

namespace App\Features\Timeline\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Stickers\SentSticker;
use App\Features\Timeline\TimelineAccess;
use App\Files\AttachmentShape;
use App\Files\ImageLadder;
use App\Files\PostAttachments;
use App\LinkCard\BodyAttachments;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use App\Models\TimelinePostMention;
use App\Models\TimelinePostTag;

/**
 * `visibility` is always a string slug, never the raw int: Open is 0 and reads as falsy in JS.
 */
class TimelinePostSerializer
{
    /**
     * What a digest row draws. The caller loads `replies_count`.
     *
     * @return array{id: int, body: string, replyCount: int, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}, createdAt: string}
     */
    public static function summary(TimelinePost $post): array
    {
        return [
            'id' => $post->getKey(),
            'body' => $post->body,
            'replyCount' => $post->replies_count ?? 0,
            'author' => MemberRefSerializer::ref($post->member),
            'createdAt' => $post->created_at->toIso8601String(),
        ];
    }

    /**
     * The caller has already gated the viewer's read of the post, which `canEdit` and `canDelete` rely on.
     *
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the row's chips, passed rather than read off the model so a page costs one grouped read
     * @return array{id: int, body: string, mentions: list<array{memberId: int, offset: int, length: int}>, tags: list<array{tag: string, offset: int, length: int}>, visibility: string, hasImages: bool, replyCount: int, images: list<array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}>, files: list<array{id: int, url: string, name: string, byteSize: int, sizeLabel: string, type: string}>, author: array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}, linkCard: array{url: string, title: string, description: string|null, siteName: string|null, domain: string, layout: string, imageUrl: string|null, imageWidth: int|null, imageHeight: int|null, fitSources: list<array{url: string, box: int}>}|null, createdAt: string, editedAt: string|null, reactions: list<array{emoji: string, count: int, mine: bool}>, canEdit: bool, canDelete: bool, deletesAsAdministrator: bool}
     */
    public static function entry(TimelinePost $post, ?Member $viewer, array $reactions): array
    {
        $attachments = PostAttachments::of($post);
        $images = $attachments['images']->map([self::class, 'image'])->all();

        return [
            'id' => $post->getKey(),
            'body' => $post->body,
            ...SentSticker::of($post),
            // No display name travels with a range: the body already carries it, frozen at post time.
            'mentions' => $post->mentions->map(fn (TimelinePostMention $mention): array => [
                'memberId' => $mention->member_id,
                'offset' => $mention->offset,
                'length' => $mention->length,
            ])->all(),
            // The tag travels normalized because that is what its page is addressed by, while the
            // range still covers the body's own text.
            'tags' => $post->linkableTags()->map(fn (TimelinePostTag $tag): array => [
                'tag' => $tag->tag,
                'offset' => $tag->offset,
                'length' => $tag->length,
            ])->all(),
            'visibility' => $post->audience()->slug(),
            'hasImages' => $images !== [],
            // Top-level list queries eager-load withCount('replies'); a reply (never shown with a
            // count — the thread is flat) or a single route-bound post reports 0 rather than firing
            // a per-row loadCount.
            'replyCount' => $post->replies_count ?? 0,
            'images' => $images,
            'files' => $attachments['files']->map([AttachmentShape::class, 'of'])->all(),
            'author' => MemberRefSerializer::ref($post->member),
            ...BodyAttachments::for($post, $viewer),
            'createdAt' => $post->created_at->toIso8601String(),
            'editedAt' => $post->edited_at?->toIso8601String(),
            'reactions' => $reactions,
            'canEdit' => TimelineAccess::offersEdit($viewer, $post),
            'canDelete' => TimelineAccess::offersDelete($viewer, $post),
            'deletesAsAdministrator' => $viewer !== null && TimelineAccess::offersDelete($viewer, $post) && TimelineAccess::deletesAsAdministrator($viewer, $post),
        ];
    }

    /**
     * All sources are FilePolicy-gated; which one a surface takes is docs/internals/images.md,
     * "The two ladders". A row whose File is gone is tolerated defensively.
     *
     * @return array{id: int, url: string, thumbnailUrl: string, fitSources: list<array{url: string, box: int}>, cropSources: array{tall?: list<array{url: string, width: int}>, wide?: list<array{url: string, width: int}>}, width: int|null, height: int|null, animatedSources: list<array{url: string, box: int}>}
     */
    public static function image(TimelinePostImage $image): array
    {
        $file = $image->file;

        return [
            'id' => $image->getKey(),
            'url' => $file?->url() ?? '',
            ...ImageLadder::of($file),
        ];
    }
}
