<?php

declare(strict_types=1);

namespace App\Features\Import\Actions;

use App\Features\Import\ImportedPost;
use App\Files\FileUploader;
use App\Files\PostImages;
use App\Models\ImportedGroup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Puts a file in its place on an imported post, which it writes when this is the first of it to arrive. */
class ImportAttachment
{
    public function __construct(
        private readonly FileUploader $uploader,
        private readonly PostImages $images,
        private readonly ImportPosts $import,
    ) {}

    /** @return bool false when the place is taken already, or the post was deleted here */
    public function __invoke(ImportedGroup $import, ImportedPost $post, int $number, UploadedFile $file): bool
    {
        if ($this->taken($import, $post, $number)) {
            return false;
        }
        // A refused picture leaves here, before a post is written that would say nothing without it.
        $prepared = $this->uploader->prepare($file);

        return $this->images->compensating(function (callable $store) use ($import, $post, $number, $prepared): bool {
            ($this->import)($import, [$post]);
            $id = self::row($import, $post)?->id;
            if ($id === null || DB::table($post->kind->table())->where('id', $id)->lockForUpdate()->value('id') === null || $this->taken($import, $post, $number)) {
                return false;
            }
            $post->kind->images()::query()->create([
                $post->kind->imageKey() => $id,
                'file_id' => $store($prepared, $post->kind->relatedType(), (int) $id)->getKey(),
                'number' => $number,
            ]);

            return true;
        });
    }

    public function taken(ImportedGroup $import, ImportedPost $post, int $number): bool
    {
        $row = self::row($import, $post);

        return $row !== null && ($row->id === null
            || $post->kind->images()::query()->where($post->kind->imageKey(), $row->id)->where('number', $number)->exists());
    }

    /** @return object{id: int|string|null}|null */
    private static function row(ImportedGroup $import, ImportedPost $post): ?object
    {
        return DB::table('imported_posts')->where('imported_group_id', $import->getKey())->where('origin', $post->origin)->first([$post->kind->column().' as id']);
    }
}
