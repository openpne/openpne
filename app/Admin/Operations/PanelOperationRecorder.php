<?php

declare(strict_types=1);

namespace App\Admin\Operations;

use App\Admin\Items\ItemsScreen;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Gadgets\GadgetKindRegistry;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\ProfileOption;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Records the creates, edits, deletes and reorders of an administrator with what each was about. What
 * is none of these is recorded where it is done (docs/internals/administrators.md, "Operation history").
 */
final class PanelOperationRecorder
{
    /** @var array<string, string> what a record held before an edit, by class and id */
    private array $editing = [];

    public function __construct(private readonly RecordAdminOperation $record) {}

    /** Called before a save; saved() then records the edit only if it changed something. */
    public function editing(Model $record): void
    {
        $this->editing[$this->keyOf($record)] = $this->contentsOf($record);
    }

    /** @param  ItemsScreen<Model>|null  $screen  the screen it was saved on, which names what is no subject of OpenPNE's */
    public function saved(Model $record, bool $created, ?ItemsScreen $screen = null): void
    {
        $before = $this->editing[$this->keyOf($record)] ?? null;
        unset($this->editing[$this->keyOf($record)]);
        if ($before !== null && $before === $this->contentsOf($record)) {
            return;
        }

        $subject = AdminOperationSubject::of($record);

        ($this->record)(
            match (true) {
                $subject === AdminOperationSubject::Group => AdminOperationType::GroupUpdated,
                $created => AdminOperationType::ItemCreated,
                default => AdminOperationType::ItemUpdated,
            },
            PanelActor::current(),
            ...$this->describe($record->fresh() ?? $record, $screen), // its labels are written past the loaded relations
        );
    }

    /**
     * @param  class-string<Model>  $model
     * @param  Closure(): void  $reorder
     * @param  ItemsScreen<Model>|null  $screen
     */
    public function reordering(string $model, Closure $reorder, ?ItemsScreen $screen = null): void
    {
        $order = static fn (): array => $model::query()->orderBy('id')->pluck('sort_order', 'id')->all();
        $before = $order();
        $reorder();
        if ($order() === $before) {
            return;
        }

        $subject = AdminOperationSubject::ofClass($model);
        ($this->record)(
            AdminOperationType::ItemsReordered,
            PanelActor::current(),
            subject: $subject,
            details: $subject === null ? ['label' => $screen === null ? class_basename($model) : $screen::itemLabel()] : [],
        );
    }

    /**
     * @param  Closure(): mixed  $delete
     * @param  array<string, mixed>  $by  what led to it, for the record's details
     * @param  ItemsScreen<Model>|null  $screen
     */
    public function deleting(Model $record, Closure $delete, array $by = [], ?ItemsScreen $screen = null): void
    {
        // Gone already when another administrator deleted it since the list was drawn: then it is their record.
        $described = $record->newQuery()->whereKey($record->getKey())->exists() ? $this->describe($record, $screen) : null;
        $delete();
        if ($described !== null) {
            $described['details'] += $by;
            $this->recordDelete($record, $described);
        }
    }

    /**
     * The same for several of one kind, recorded together: also those that went before one that failed.
     *
     * @param  class-string<Model>  $model
     * @param  list<int>  $ids
     * @param  Closure(): mixed  $delete
     * @return int how many went
     */
    public function deletingTogether(string $model, array $ids, Closure $delete): int
    {
        $ids = $this->present($model, $ids);
        try {
            $delete();
        } finally {
            $count = $this->recordDeletedTogether($model, $ids);
        }

        return $count;
    }

    /** @param  array<string, mixed>  $described */
    private function recordDelete(Model $record, array $described): void
    {
        ($this->record)(match (true) {
            $record instanceof GroupEventMember => AdminOperationType::ParticipantRemoved,
            AdminOperationSubject::of($record)?->isConfiguration() ?? true => AdminOperationType::ItemDeleted,
            default => AdminOperationType::ContentDeleted,
        }, PanelActor::current(), ...$described);
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int>  $ids
     */
    private function recordDeletedTogether(string $model, array $ids): int
    {
        $count = count($ids) - count($this->present($model, $ids));

        if ($count > 0) {
            ($this->record)(AdminOperationType::FilesDeleted, PanelActor::current(), subject: AdminOperationSubject::ofClass($model), details: ['count' => $count]);
        }

        return $count;
    }

    /**
     * Whose it was, when it was written and where, or an administrator's item by its name. Never the
     * title or text of what a member wrote, which would outlive its deletion here.
     *
     * @param  ItemsScreen<Model>|null  $screen
     * @return array{memberId: int|null, subject: AdminOperationSubject|null, subjectId: int, details: array<string, mixed>}
     */
    private function describe(Model $record, ?ItemsScreen $screen = null): array
    {
        $subject = AdminOperationSubject::of($record);
        $details = $subject === null ? ['label' => $screen === null ? class_basename($record) : $screen::itemLabel()] : [];

        if ($subject === AdminOperationSubject::Group || $subject?->isConfiguration()) {
            $details['name'] = $this->nameOf($record);
        } elseif ($subject === null && $screen !== null) {
            $details['name'] = $screen->nameOf($record);
        } elseif ($subject !== AdminOperationSubject::File && $record->getAttribute('created_at') !== null) {
            $details['posted_at'] = $record->getAttribute('created_at')->getTimestamp();
        }

        $group = match (true) {
            $record instanceof GroupTopic, $record instanceof GroupEvent, $record instanceof GroupMessage => $record->group,
            $record instanceof GroupTopicComment => $record->topic?->group,
            $record instanceof GroupEventComment, $record instanceof GroupEventMember => $record->event?->group,
            default => null,
        };
        if ($group !== null) {
            $details['group'] = $group->name;
        }

        $memberId = $record->getAttribute('member_id');

        return [
            'memberId' => $memberId === null ? null : (int) $memberId,
            'subject' => $subject,
            'subjectId' => (int) $record->getKey(),
            'details' => array_filter($details, static fn (mixed $value): bool => $value !== null && $value !== ''),
        ];
    }

    private function nameOf(Model $record): string
    {
        return match (true) {
            $record instanceof Navigation, $record instanceof Profile => $record->getCaption('ja_JP') ?: $record->getCaption('en'),
            $record instanceof ProfileOption => $record->getLabel('ja_JP') ?: $record->getLabel('en'),
            $record instanceof Gadget => GadgetKindRegistry::find($record->name)?->label() ?? $record->name,
            default => (string) $record->getAttribute('name'),
        };
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int>  $ids
     * @return list<int> those that are still there
     */
    private function present(string $model, array $ids): array
    {
        $key = (new $model)->getKeyName();

        return $model::query()->whereIntegerInRaw($key, $ids)->pluck($key)->all();
    }

    private function keyOf(Model $record): string
    {
        return $record::class.':'.$record->getKey();
    }

    /**
     * What an edit page can change of it: its row, its labels and a gadget's configuration. Labels are
     * read as the page shows them, with their fallbacks, since a save writes the fallback it was shown.
     */
    private function contentsOf(Model $record): string
    {
        $stored = $record->fresh() ?? $record;
        $labels = static fn (Closure $label): array => array_map($label, ['ja_JP', 'en']);

        return serialize([
            // A row brought from OpenPNE 3 may hold '' where a save writes null.
            array_map(static fn (mixed $value): mixed => $value === '' ? null : $value, Arr::except($stored->getAttributes(), [$record->getUpdatedAtColumn()])),
            match (true) {
                $stored instanceof Navigation => $labels(fn (string $lang): string => $stored->getCaption($lang)),
                $stored instanceof Profile => $labels(fn (string $lang): array => [$stored->getCaption($lang), (string) $stored->getInfo($lang)]),
                $stored instanceof ProfileOption => $labels(fn (string $lang): string => $stored->getLabel($lang)),
                // A save writes a row for every field the form shows, blank ones and defaults included.
                $stored instanceof Gadget => $stored->configs
                    ->mapWithKeys(fn (GadgetConfig $config): array => [$config->name => (string) $config->value])
                    ->reject(fn (string $value): bool => $value === '')
                    ->union(GadgetKindRegistry::configDefaults($stored->name, $stored->context))
                    ->sortKeys()
                    ->all(),
                default => [],
            },
        ]);
    }
}
