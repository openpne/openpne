<?php

declare(strict_types=1);

namespace App\Features\Stickers;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\Stickers\Actions\DeleteSticker;
use App\Features\Stickers\Actions\RegisterGroupSticker;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sticker\StoreGroupStickerRequest;
use App\Http\Requests\Sticker\UpdateGroupStickerRequest;
use App\Models\Group;
use App\Models\Sticker;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** The pictures one group's talk and board offer, kept by those who may edit the group. Only Modern sends stickers, so it alone has the screen. */
class GroupStickerController extends Controller
{
    public function index(Request $request, Group $group): InertiaResponse|RedirectResponse
    {
        app(ViewerRelations::class)->warmRoles($this->viewer(), [$group->getKey()]);
        $this->authorizeManager($group);

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        return Inertia::render('community/stickers', [
            'group' => GroupSerializer::summary($group),
            'stickers' => Sticker::query()
                ->where('group_id', $group->getKey())
                ->with('file')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (Sticker $sticker): array => [...PictureSticker::face($sticker), 'isEnabled' => $sticker->is_enabled])
                ->all(),
            'limit' => PictureSticker::MAX_PER_GROUP,
            'nameLength' => PictureSticker::MAX_NAME,
            'openSections' => GroupPlace::openSections($group, $this->viewer()),
        ]);
    }

    public function store(StoreGroupStickerRequest $request, Group $group, RegisterGroupSticker $action): RedirectResponse
    {
        $this->authorizeManager($group);

        try {
            $action($this->viewer(), $group, $request->validated('name'), $request->file('image'));
        } catch (GroupActionException) {
            // Lost the role while waiting for the lock: answer as the entry gate does.
            abort(404);
        }

        return redirect()->route('group.stickers.index', $group)->with('status', __('Sticker added.'));
    }

    public function update(UpdateGroupStickerRequest $request, Group $group, Sticker $sticker): RedirectResponse
    {
        $this->authorizeManager($group, $sticker);
        $sticker->update($request->validated());

        return redirect()->route('group.stickers.index', $group)->with('status', __('Saved.'));
    }

    public function delete(Group $group, Sticker $sticker, DeleteSticker $action): RedirectResponse
    {
        $this->authorizeManager($group, $sticker);
        $action($sticker);

        return redirect()->route('group.stickers.index', $group)->with('status', __('Sticker deleted.'));
    }

    private function authorizeManager(Group $group, ?Sticker $sticker = null): void
    {
        abort_unless(Gate::allows('update', $group), 404);
        abort_unless($sticker === null || (int) $sticker->group_id === (int) $group->getKey(), 404);
    }
}
