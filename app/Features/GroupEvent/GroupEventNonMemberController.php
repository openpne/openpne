<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Actions\SetNonMember;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\Post\PostAccess;
use App\Http\Controllers\Controller;
use App\Models\GroupEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Modern's form on the list of participants; Classic shows who is there (docs/internals/group-boards.md, "People without an account"). */
class GroupEventNonMemberController extends Controller
{
    public function store(Request $request, GroupEvent $event, SetNonMember $set): RedirectResponse
    {
        // Before the fields: what is wrong with them is not for who may not add anybody.
        abort_unless(PostAccess::canEdit($this->viewer(), $event), 404);
        $sent = $request->validate(['name' => ['required', 'string', 'max:'.EventNonMembers::NAME_MAX], 'slot_id' => ['nullable', 'integer']], attributes: ['name' => __('Name')]);

        try {
            $done = $set->add($this->viewer(), $event, $sent['name'], isset($sent['slot_id']) ? (int) $sent['slot_id'] : null);
        } catch (GroupEventActionException $e) {
            throw ValidationException::withMessages(['name' => $e->reason->rosterMessage() ?? abort(404)]);
        }
        if ($done === 'unchanged') {
            throw ValidationException::withMessages(['name' => __('Somebody of this name is on the list already.')]);
        }

        return redirect()->route('group.events.member_list', $event)->with('status', $done === 'moved' ? __('Changed the slot.') : __('Added.'));
    }

    public function delete(GroupEvent $event, int $person, SetNonMember $set): RedirectResponse
    {
        try {
            $set->remove($this->viewer(), $event, $person);
        } catch (GroupEventActionException) {
            abort(404);
        }

        return redirect()->route('group.events.member_list', $event)->with('status', __('Removed.'));
    }
}
