<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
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
            $made = null;
            // Somebody was first, or it is a second press: what is there stands. The hold above keeps two apart.
            if (! Todo::query()->where('group_message_id', $message->getKey())->exists()) {
                $list = $data->listId === null ? $this->save->usual($author, $message->group) : $message->group->todoLists()->find($data->listId);
                if ($list === null) {
                    throw ValidationException::withMessages(['list' => __('Someone has deleted this list.')]);
                }
                $made = ($this->create)($author, $list->setRelation('group', $message->group), $data, $message);
                TalkReactionVersion::bump($message);
            }

            $now = GroupMessage::query()->find($message->getKey());

            // The very one, so that the caller can tell its own (wasRecentlyCreated) from one that was there.
            return $made === null ? $now : $now?->setRelation('todo', $made->refresh());
        }, attempts: 3);
    }
}
