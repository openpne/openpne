<?php

declare(strict_types=1);

namespace App\Features\Group\Serializers;

use App\Features\Group\GroupPhotoPage;
use App\Features\Group\GroupPhotoSource;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Features\Home\Serializers\PageSections;
use App\Files\FileOwners;
use App\Files\PostAttachments;
use App\Models\Group;
use App\Models\Member;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/** The pictures of a group: the newest few on its top page, and all of them on their own (GroupPhotos). */
final class GroupPhotoSerializer
{
    /**
     * Without the comments' pictures, whose read follows the comments of the group or the pictures of
     * the site: every visit to the group would pay for it. Each source is read only when its section is
     * open, and by when it was posted: a comment on an old topic does not make its pictures new.
     *
     * @param  array{talk: bool, topic: bool, event: bool}  $open  GroupPlace::openSections()
     * @return list<array{source: string, href: string, at: string, image: array}>
     */
    public static function strip(Member $viewer, Group $group, array $open): array
    {
        $parents = [];
        foreach ([GroupPhotoSource::Talk, GroupPhotoSource::Topic, GroupPhotoSource::Event] as $source) {
            if (! $open[$source->section()]) {
                continue;
            }
            $posts = match ($source) {
                GroupPhotoSource::Talk => $group->messages(),
                GroupPhotoSource::Topic => $group->topics(),
                GroupPhotoSource::Event => $group->events(),
            };
            $posts = $posts->whereHas('pictures')->with('images.file')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(PageSections::PHOTOS)->get();
            foreach ($posts as $post) {
                $post->setRelation('group', $group);
                $parents[] = [
                    'source' => $source->value,
                    'at' => $post->created_at,
                    'id' => $post->getKey(),
                    'href' => self::href($source, $post),
                    'images' => self::readableImages($viewer, $source, $post),
                ];
            }
        }

        return PageSections::photosFromParents($parents);
    }

    /** @return list<array{source: string, href: string, at: string, image: array}> */
    public static function tiles(Member $viewer, GroupPhotoPage $page): array
    {
        $tiles = [];
        foreach ($page->posts as ['source' => $source, 'post' => $post]) {
            foreach (self::readableImages($viewer, $source, $post) as $image) {
                $tiles[] = ['source' => $source->value, 'href' => self::href($source, $post), 'at' => $post->created_at->toIso8601String(), 'image' => $image];
            }
        }

        return $tiles;
    }

    /** The post itself: a message where the talk scrolls to it, a comment on the page of its thread that holds it. */
    private static function href(GroupPhotoSource $source, Model $post): string
    {
        $id = $post->getKey();

        return match ($source) {
            GroupPhotoSource::Talk => "/groups/{$post->group_id}/talk?m={$id}",
            GroupPhotoSource::Topic => "/topics/{$id}",
            GroupPhotoSource::Event => "/events/{$id}",
            GroupPhotoSource::TopicComment => self::commentHref("/topics/{$post->group_topic_id}", $post, GroupTopicCommentThread::SIZE),
            GroupPhotoSource::EventComment => self::commentHref("/events/{$post->group_event_id}", $post, GroupEventCommentThread::SIZE),
        };
    }

    /** Threads page newest first (GroupPhotos counts the newer ones). */
    private static function commentHref(string $thread, Model $comment, int $size): string
    {
        $page = intdiv((int) $comment->getAttribute('newer_count'), $size) + 1;

        return $thread.($page > 1 ? "?page={$page}" : '')."#comment-{$comment->getKey()}";
    }

    /**
     * Every candidate is asked again here, per file, through the policy that guards the bytes: one
     * that refuses or is gone is left out in silence, with nothing in the payload saying so. Lazy on
     * purpose — photosFromParents walks this only as far as the cap reaches.
     *
     * @return Generator<int, array>
     */
    private static function readableImages(Member $viewer, GroupPhotoSource $source, Model $post): Generator
    {
        app(FileOwners::class)->note($post);
        $shape = match ($source) {
            GroupPhotoSource::Talk => GroupMessageSerializer::image(...),
            GroupPhotoSource::Topic, GroupPhotoSource::TopicComment => GroupTopicSerializer::image(...),
            GroupPhotoSource::Event, GroupPhotoSource::EventComment => GroupEventSerializer::image(...),
        };

        foreach (PostAttachments::partition($post->images)['images'] as $image) {
            $file = $image->file;

            if ($file === null || $file->related_entity_id !== $post->getKey()) {
                continue;
            }
            // FilePolicy authorizes against the owner the file declares, so a file belonging elsewhere
            // could pass the Gate on that owner's terms; instanceof absorbs the legacy morph aliases.
            $ownerClass = Relation::getMorphedModel($file->related_entity_type ?? '');
            if ($ownerClass === null || ! $post instanceof $ownerClass) {
                continue;
            }

            if (Gate::forUser($viewer)->allows('view', $file)) {
                yield $shape($image);
            }
        }
    }
}
