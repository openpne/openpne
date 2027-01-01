<?php

declare(strict_types=1);

namespace App\Features\Post\Actions;

use App\Features\Diary\Events\DiaryPosted;
use App\Features\GroupEvent\Events\EventPosted;
use App\Features\GroupTopic\Events\TopicPosted;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Post\Audience;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Files\ImageEdit;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\File;
use App\Models\Member;
use App\Models\Post;
use App\Support\BodyFormat;
use Closure;
use Illuminate\Http\UploadedFile;

/** What a post with a title is written by, whatever its kind: a diary, a topic, an event. Each kind's own Action fills its columns. */
class WritePost
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * @template TPost of Post
     *
     * @param  TPost  $post  filled and not yet saved
     * @param  array<int, UploadedFile>  $images  attached images (slot 1..N), at most the upload cap
     * @param  (Closure(TPost): void)|null  $save  in place of a plain save, inside the transaction
     * @return TPost
     */
    public function create(Member $author, Post $post, array $images, ?PollDraft $poll, ?Closure $save = null): Post
    {
        $this->images->attach(
            $post::KIND->value,
            $images,
            persist: function () use ($post, $poll, $save): Post {
                // One instant for both: created_at is not fillable, so it is forced.
                if ($post::KIND->audience() === Audience::Group) {
                    $post->forceFill(['created_at' => $now = now(), 'bumped_at' => $now]);
                }
                $save === null ? $post->save() : $save($post);
                CreatePoll::in($post, $poll);

                return $post;
            },
            relation: fn (Post $post) => $post->images(),
        );

        match ($post::KIND) {
            PostKind::Diary => DiaryPosted::dispatch($post, $author),
            PostKind::Topic => TopicPosted::dispatch($post, $author),
            PostKind::Event => EventPosted::dispatch($post, $author),
        };
        SyncLinkCard::for($post);

        return $post;
    }

    /**
     * Image bytes are rollback-safe: new uploads are compensated if the transaction fails, and removed images' bytes are purged
     * only after commit.
     *
     * @template TPost of Post
     *
     * @param  TPost  $post
     * @param  Closure(TPost): (BodyFormat|null)  $fill  writes the form on the post as it is under the lock, and answers its format, null for no change
     * @param  (Closure(TPost): void)|null  $saved  inside the transaction, once the post is saved
     * @param  (Closure(): void)|null  $first  inside the transaction, ahead of the post's own lock
     *
     * @throws PostActionException
     */
    public function update(Member $actor, Post $post, ImageEdit $images, ?PollDraft $poll, Closure $fill, ?Closure $saved = null, ?Closure $first = null): void
    {
        if (! PostAccess::canEdit($actor, $post)) {
            throw new PostActionException(PostActionFailure::CannotEdit);
        }

        $removedFiles = $this->images->compensating(function (callable $store) use ($post, $images, $poll, $fill, $saved, $first): array {
            $first?->__invoke();

            // Serialize concurrent edits: the free-slot read below and the inserts must not interleave with another edit, or both
            // could claim the same slot (number is not unique) or push past the image cap.
            // From the locked row: a save writes only what differs from the model, and the one loaded before the lock can be older than another save.
            $post->setRawAttributes($post->newQuery()->whereKey($post->getKey())->lockForUpdate()->firstOrFail()->getAttributes(), sync: true);

            $format = $fill($post);
            // An op3 body keeps its format regardless of input: op3 is a migration-only format with no
            // author-facing editor, so an edit must never convert it (invariant, not just validation).
            if ($format !== null && $post->format !== BodyFormat::Op3) {
                $post->format = $format;
            }
            // edited_at marks a name or body change, on a board; an edit never lifts the thread there.
            if ($post::KIND->audience() === Audience::Group && $post->isDirty(['name', 'body'])) {
                $post->edited_at = now();
            }
            // Detached in the same write as the body it was derived from, so a reader in between
            // never sees the new text under the old card.
            $post->clearLinkCardIfBodyChanged();
            $post->save();
            CreatePoll::in($post, $poll);
            $saved?->__invoke($post);

            // This post's images only (an id from another is ignored), and their Files are purged after commit.
            $removed = $post->images()->whereKey($images->removals)->with('file')->get();
            File::disown(...$removed->pluck('file')->filter());
            $post->images()->whereKey($removed->modelKeys())->delete();

            // Recheck the count under the lock: the request validated against the pre-lock state,
            // so a concurrent edit could leave too few slots.
            $free = array_values(array_diff(range(1, PostImages::MAX_IMAGES), $post->images()->pluck('number')->all()));
            if (count($images->additions) > count($free)) {
                throw new PostActionException(PostActionFailure::TooManyImages);
            }
            foreach ($images->additions as $index => $upload) {
                $file = $store($upload, $post::KIND->value, (int) $post->getKey());
                $post->images()->create(['file_id' => $file->getKey(), 'number' => $free[$index]]);
            }

            return $removed->pluck('file')->filter()->values()->all();
        });

        foreach ($removedFiles as $file) {
            $file->delete();
        }

        SyncLinkCard::for($post);
    }
}
