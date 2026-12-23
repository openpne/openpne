<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Gadgets\GadgetKindRegistry;
use App\Models\Gadget;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\ProfileOption;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Enums\ActionStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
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

    public function __construct(private readonly RecordAdminOperation $record)
    {
        $this->deleting = new WeakMap;
    }

    public function calling(Action $action): void
    {
        if ($action instanceof DeleteAction && ($record = $action->getRecord()) instanceof Model && ! $record instanceof Member) {
            $this->deleting[$action] = $this->describe($record);
        }

        if ($action instanceof DeleteBulkAction) {
            $this->deleting[$action] = ['ids' => $action->getSelectedRecords()->map(fn (Model $record): int => (int) $record->getKey())->all()];
        }
    }

    public function called(Action $action): void
    {
        if ($action instanceof DeleteBulkAction && isset($this->deleting[$action])) {
            $this->recordBulkDelete($action, $this->deleting[$action]['ids']);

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

    public function saved(Model $record, bool $created): void
    {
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

    /** @param  class-string<Model>  $model */
    public function reordered(string $model): void
    {
        $subject = AdminOperationSubject::ofClass($model);

        ($this->record)(
            AdminOperationType::ItemsReordered,
            PanelActor::current(),
            subject: $subject,
            details: $subject === null ? ['label' => class_basename($model)] : [],
        );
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

    /** @param  list<int>  $ids */
    private function recordBulkDelete(DeleteBulkAction $action, array $ids): void
    {
        $model = $action->getModel();
        $left = $model::query()->whereIntegerInRaw((new $model)->getKeyName(), $ids)->count();
        $count = count($ids) - $left;

        if ($count > 0) {
            ($this->record)(AdminOperationType::FilesDeleted, PanelActor::current(), subject: AdminOperationSubject::ofClass($model), details: ['count' => $count]);
        }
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
}
