<?php

declare(strict_types=1);

namespace App\Admin\Files;

use App\Admin\Lists\AdminList;
use App\Admin\Lists\ListFilter;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Filament\Support\CollatedSearch;
use App\Filament\Support\IdSearch;
use App\Models\DirectMessage;
use App\Models\File;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\TimelinePost;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/** @extends AdminList<File> */
final class FileList extends AdminList
{
    /** The filter's value for a file marked public, which has no owner. */
    private const string PUBLIC = 'public';

    protected function query(): Builder
    {
        return File::query();
    }

    protected function searches(): array
    {
        return [IdSearch::exact(), CollatedSearch::on('original_filename'), CollatedSearch::on('name')];
    }

    protected function sorts(): array
    {
        $by = static fn (string $column): Closure => static fn (Builder $query, string $direction) => $query->orderBy($column, $direction);

        return ['byte_size' => $by('byte_size'), 'created_at' => $by('created_at')];
    }

    protected function filters(): array
    {
        // Several aliases may stand for one kind, those of earlier versions among them.
        $aliases = [];
        foreach (Relation::morphMap() as $alias => $model) {
            $aliases[$model][] = $alias;
        }
        $owners = [];
        foreach ($aliases as $model => $names) {
            $owners[$names[0]] = self::kind($model);
        }

        return [
            ListFilter::choice('owner', __('Used in'), [...$owners, self::PUBLIC => __('Public')], static fn (Builder $query, string $owner) => $owner === self::PUBLIC
                ? $query->where('explicit_visibility', File::VISIBILITY_PUBLIC)
                : $query->whereIn('related_entity_type', $aliases[Relation::getMorphedModel($owner)])),
            ListFilter::choice('type', __('Type'), ['image' => __('Images'), 'other' => __('Non-images')], static fn (Builder $query, string $type) => $query->where('type', $type === 'image' ? 'like' : 'not like', 'image/%')),
        ];
    }

    protected function row(Model $record): array
    {
        $raw = route('admin.file.raw', ['file' => $record->getKey()]);
        $public = $record->explicit_visibility === File::VISIBILITY_PUBLIC;

        return [
            'id' => $record->id,
            'name' => Str::trim((string) $record->original_filename) ?: $record->name,
            'key' => $record->name,
            'picture' => str_starts_with((string) $record->type, 'image/') && $record->byte_size > 0 ? $raw : null,
            'downloadUrl' => $raw.'?download=1',
            'publicUrl' => $public ? $record->publicUrl() : null,
            'owner' => match (true) {
                $public => __('Public'),
                $record->related_entity_type === null => null,
                default => self::kind(Relation::getMorphedModel($record->related_entity_type) ?? $record->related_entity_type).' #'.$record->related_entity_id,
            },
            'type' => $record->type,
            'size' => Number::fileSize((int) $record->byte_size),
            'createdAt' => self::time($record->created_at),
            'takes' => match ($record->related_entity_type) {
                'siteReaction' => __('This is the picture of a reaction. The reaction goes with it, and is also taken away from everything members gave it to.'),
                'sticker' => __('This is the picture of a sticker. The sticker goes with it, and messages sent as it show its name instead.'),
                default => null,
            },
        ];
    }

    /** @param  string  $model  a class, or an alias that a package no longer there left behind */
    private static function kind(string $model): string
    {
        return match ($model) {
            Member::class => __('Member'),
            DirectMessage::class => __('Message'),
            GroupMessage::class => __('Talk message'),
            TimelinePost::class => __('%Activity% post'),
            default => AdminOperationSubject::ofClass($model)?->label() ?? class_basename($model),
        };
    }
}
