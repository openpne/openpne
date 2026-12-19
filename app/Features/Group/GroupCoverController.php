<?php

namespace App\Features\Group;

use App\Features\Group\Actions\RemoveGroupCover;
use App\Features\Group\Actions\SetGroupCover;
use App\Features\Group\Exceptions\GroupActionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CoverImageRequest;
use App\Models\Group;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class GroupCoverController extends Controller
{
    public function update(CoverImageRequest $request, int $group, SetGroupCover $action): RedirectResponse
    {
        $model = $this->manageable($group);

        try {
            $action($this->viewer(), $model, $request->file('cover_image'));
        } catch (GroupActionException) {
            // Lost the role while waiting for the lock: answer as the entry gate does.
            abort(404);
        }

        return redirect()->route('group.edit', ['id' => $model->getKey()])->with('status', __('Header image updated.'));
    }

    public function destroy(int $group, RemoveGroupCover $action): RedirectResponse
    {
        $model = $this->manageable($group);

        try {
            $action($this->viewer(), $model);
        } catch (GroupActionException) {
            abort(404);
        }

        return redirect()->route('group.edit', ['id' => $model->getKey()])->with('status', __('Header image removed.'));
    }

    private function manageable(int $id): Group
    {
        $group = Group::findOrFail($id);
        abort_unless(Gate::allows('update', $group), 404);

        return $group;
    }
}
