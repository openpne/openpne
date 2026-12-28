<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A to-do made from a talk message, which then says so. */
class AddMessageToTodos
{
    public function __construct(private readonly CreateTodo $create, private readonly SaveTodoList $save) {}

    /**
     * @return GroupMessage|null the message as it now stands, or null where it has been deleted
     *
     * @throws ValidationException
     */
    public function __invoke(Member $author, GroupMessage $message, TodoData $data): ?GroupMessage
    {
        if (! GroupTodoAccess::canUse($message->group, $author)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $message, $data): ?GroupMessage {
            if (! TalkWriteLock::hold($message)) {
                return null;
            }
            // Somebody was first, or it is a second press: what is there stands. The hold above keeps two apart.
            if (! Todo::query()->where('group_message_id', $message->getKey())->exists()) {
                $list = $data->listId === null ? $this->usualList($author, $message->group) : $message->group->todoLists()->find($data->listId);
                if ($list === null) {
                    throw ValidationException::withMessages(['list' => __('Someone has deleted this list.')]);
                }
                ($this->create)($author, $list->setRelation('group', $message->group), $data, $message);
                TalkReactionVersion::bump($message);
            }

            return GroupMessage::query()->find($message->getKey());
        }, attempts: 3);
    }

    /** Where none was picked. A group that has none yet is not sent away to make one first. */
    private function usualList(Member $author, Group $group): TodoList
    {
        return $group->todoLists()->where('is_plain', false)->orderBy('id')->first()
            ?? ($this->save)($author, $group, null, __('To-dos'), false);
    }
}
