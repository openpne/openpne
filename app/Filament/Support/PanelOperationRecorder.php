<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Gadgets\GadgetKindRegistry;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\ProfileOption;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Enums\ActionStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use WeakMap;

/**
 * Records every create, edit and delete made through Filament's own pages and actions, so a new
 * resource is covered without a line of its own. What does not go through them is recorded where it
 * is done (docs/internals/administrators.md, "Operation history").
 */
final class PanelOperationRecorder
{
    /** @var WeakMap<Action, array<string, mixed>> what a delete is about to remove, read while it is still there */
    private WeakMap $deleting;

    /** @var array<string, string> what a record held before an edit, by class and id */
    private array $editing = [];

    public function __construct(private readonly RecordAdminOperation $record)
    {
        $this->deleting = new WeakMap;
    }

    public function calling(Action $action): void
    {
        if ($action instanceof DeleteAction && ($record = $action->getRecord()) instanceof Model && ! $record instanceof Member) {
            // Gone already when another administrator deleted it since the list was drawn: then it is their record.
            if ($record->newQuery()->whereKey($record->getKey())->exists()) {
                $this->deleting[$action] = $this->describe($record);
            }
        }

        if ($action instanceof EditAction && ($record = $action->getRecord()) instanceof Model) {
            $this->editing($record);
        }

        if ($action instanceof DeleteBulkAction) {
            $ids = $action->getSelectedRecords()->map(fn (Model $record): int => (int) $record->getKey())->all();
            $this->deleting[$action] = ['ids' => $this->present($action->getModel(), $ids)];
        }
    }

    public function called(Action $action): void
    {
        if ($action instanceof DeleteBulkAction && isset($this->deleting[$action])) {
            $this->recordDeletedTogether($action->getModel(), $this->deleting[$action]['ids']);

            return;
        }

        if ($action instanceof DeleteAction && isset($this->deleting[$action])) {
            if ($action->getStatus() === ActionStatus::Success) {
                $this->recordDelete($action->getRecord(), $this->deleting[$action]);
            }

            return;
        }

        // On a resource's own page the page's event says it (saved()).
        if (($action instanceof CreateAction || $action instanceof EditAction) && $action->getLivewire() instanceof RelationManager && ($record = $action->getRecord()) instanceof Model) {
            $this->saved($record, $action instanceof CreateAction);
        }
    }

    /** Called before a save; saved() then records the edit only if it changed something. */
    public function editing(Model $record): void
    {
        $this->editing[$this->keyOf($record)] = $this->contentsOf($record);
    }

    public function saved(Model $record, bool $created): void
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
            ...$this->describe($record->fresh() ?? $record), // its labels are written past the loaded relations
        );
    }

    /**
     * @param  class-string<Model>  $model
     * @param  Closure(): void  $reorder
     */
    public function reordering(string $model, Closure $reorder): void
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
            details: $subject === null ? ['label' => class_basename($model)] : [],
        );
    }

    /**
     * For a delete made outside Filament's actions.
     *
     * @param  Closure(): mixed  $delete
     */
    public function deleting(Model $record, Closure $delete): void
    {
        // Gone already when another administrator deleted it since the list was drawn: then it is their record.
        $described = $record->newQuery()->whereKey($record->getKey())->exists() ? $this->describe($record) : null;
        $delete();
        if ($described !== null) {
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
     * @return array{memberId: int|null, subject: AdminOperationSubject|null, subjectId: int, details: array<string, mixed>}
     */
    private function describe(Model $record): array
    {
        $subject = AdminOperationSubject::of($record);
        $details = $subject === null ? ['label' => class_basename($record)] : [];

        if ($subject === AdminOperationSubject::Group || $subject?->isConfiguration()) {
            $details['name'] = $this->nameOf($record);
        } elseif ($subject !== AdminOperationSubject::File && $record->getAttribute('created_at') !== null) {
            $details['posted_at'] = $record->getAttribute('created_at')->getTimestamp();
        }

        $group = match (true) {
            $record instanceof GroupTopic, $record instanceof GroupEvent => $record->group,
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
