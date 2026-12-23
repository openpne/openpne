<?php

namespace App\Files;

use App\Jobs\DrawImageVariants;
use App\Models\File;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A byte write outside the database and the cache disk are not part of the surrounding transaction, so
 * compensating() tracks every File it stores and deletes their bytes and canonical best-effort when that
 * transaction, or one it is nested in, rolls back. FileUploader only undoes a failure inside its own call,
 * never a later one in the outer transaction.
 */
class PostImages
{
    /** OpenPNE 3 app_community_topic/event_max_image_file_num (default): images per post. */
    public const MAX_IMAGES = 3;

    /** The related types whose serializers ship ImageLadder, so the rungs drawn ahead are the ones a page asks for. */
    private const LADDER_TYPES = [
        'timelinePost', 'diary', 'diaryComment', 'groupTopic', 'groupTopicComment',
        'groupEvent', 'groupEventComment', 'directMessage', 'groupMessage',
    ];

    public function __construct(
        private readonly FileUploader $uploader,
    ) {}

    /**
     * @template T
     *
     * @param  callable(callable(UploadedFile|PreparedUpload, string, int): File): T  $work
     * @param  string|null  $field  the form field a refused picture is reported on, in place of the related type's
     * @return T
     */
    public function compensating(callable $work, ?string $field = null): mixed
    {
        $stored = [];
        $store = function (UploadedFile|PreparedUpload $upload, string $relatedType, int $relatedId) use (&$stored, $field): File {
            // count($stored) is this upload's 0-based slot (nothing tracked yet for it).
            $prepared = $upload instanceof PreparedUpload ? $upload : $this->prepare($upload, $relatedType, count($stored), $field);
            $file = $this->uploader->save($prepared, $relatedType, $relatedId);
            $stored[] = $file;

            if (in_array($relatedType, self::LADDER_TYPES, true)) {
                DrawImageVariants::for($file);
            }

            return $file;
        };

        $undo = function () use (&$stored): void {
            // Taken before the first query: on a lost connection that query reconnects, and reconnecting
            // rolls back again, which calls this again.
            $files = $stored;
            $stored = [];

            foreach ($files as $file) {
                $this->uploader->undo($file);
            }
        };

        // Undone by the rollback itself, not by catching: an after-commit callback that throws comes out of
        // transaction() too, once the post and its pictures are committed.
        return DB::transaction(function () use ($work, $store, $undo): mixed {
            DB::afterRollBack($undo);

            return $work($store);
        });
    }

    /**
     * Run $persist (which creates and returns the post) and attach $uploads to it as numbered
     * images (slot 1..N), all in one transaction. Returns the persisted post.
     *
     * The pictures are processed before it opens. The post takes its id at the insert, and an open
     * conversation that reads a later id before the commit never asks for an earlier one, so as little
     * as can be stands between the two.
     *
     * @template TPost of Model
     *
     * @param  array<int, UploadedFile>  $uploads
     * @param  callable(): TPost  $persist
     * @param  callable(TPost): HasMany<Model, TPost>  $relation
     * @return TPost
     */
    public function attach(string $relatedType, array $uploads, callable $persist, callable $relation): Model
    {
        $prepared = [];
        foreach (array_values($uploads) as $slot => $upload) {
            $prepared[] = $this->prepare($upload, $relatedType, $slot, null);
        }

        return $this->compensating(function (callable $store) use ($relatedType, $prepared, $persist, $relation): Model {
            $post = $persist();

            foreach ($prepared as $index => $upload) {
                $file = $store($upload, $relatedType, (int) $post->getKey());
                $relation($post)->create(['file_id' => $file->getKey(), 'number' => $index + 1]);
            }

            return $post;
        });
    }

    private function prepare(UploadedFile $upload, string $relatedType, int $slot, ?string $field): PreparedUpload
    {
        try {
            return $this->uploader->prepare($upload);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw $this->processingFailed($relatedType, $slot, $e, $field);
        }
    }

    /**
     * The shared picker surfaces both `images` and `images.N`, so a multi-image form keys
     * `images.{slot}` where a single-image form keys `image`. A related type with no member-facing
     * field keeps the raw exception, which its own Filament caller converts.
     */
    private function processingFailed(string $relatedType, int $slot, ImageProcessingException|ImageProcessorUnavailableException $e, ?string $field): Throwable
    {
        $field ??= match ($relatedType) {
            'timelinePost', 'group' => 'image',
            'diary', 'diaryComment', 'groupTopic', 'groupTopicComment',
            'groupEvent', 'groupEventComment', 'directMessage', 'groupMessage' => 'images.'.$slot,
            default => null,
        };

        return $field === null
            ? $e
            : ValidationException::withMessages([$field => [$e::userMessage()]]);
    }
}
