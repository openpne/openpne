<?php

declare(strict_types=1);

namespace App\Features\Group;

use App\Features\Group\Queries\GroupPhotoMonths;
use App\Features\Group\Queries\GroupPhotos;
use App\Features\Group\Serializers\GroupPhotoSerializer;
use App\Features\Group\Serializers\GroupSerializer;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollMetadata;

/** Every picture of a group (docs/internals/group-boards.md, "Photos"). Modern only, as OpenPNE 3 had none. */
class GroupPhotoController extends Controller
{
    /** Posts with a picture, each of up to three. */
    private const POSTS = 30;

    public function __invoke(Request $request, Group $group, GroupPhotos $query, GroupPhotoMonths $months): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        $open = GroupPlace::openSections($group, $viewer);
        abort_unless(GroupPlace::hasPhotos($open), 404);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        $before = GroupPhotoCursor::tryParse($request->query(StreamRequest::PARAM));
        $read = null;
        // Not read where the months alone are asked for.
        $page = function () use (&$read, $query, $group, $open, $before, $request): GroupPhotoPage {
            return $read ??= $this->read($query, $group, $open, $before, $request->query('month'));
        };

        return Inertia::render('group/photos', [
            'group' => GroupSerializer::summary($group),
            'photos' => Inertia::scroll(
                fn () => ['data' => GroupPhotoSerializer::tiles($viewer, $page())],
                metadata: fn () => new ScrollMetadata(StreamRequest::PARAM, null, $page()->older?->__toString(), $before?->__toString()),
            ),
            'months' => Inertia::optional(fn () => $months($group, $open)),
            'streamGeneration' => StreamProps::generation(),
            'openSections' => $open,
        ]);
    }

    /**
     * From the end of the month asked for, and from the newest where nothing is that old.
     *
     * @param  array{talk: bool, topic: bool, event: bool}  $open
     */
    private function read(GroupPhotos $query, Group $group, array $open, ?GroupPhotoCursor $before, mixed $month): GroupPhotoPage
    {
        $from = $before ?? GroupPhotoCursor::endOf($month);
        $page = $query($group, $open, $from, self::POSTS);

        return $page->posts === [] && $before === null && $from !== null ? $query($group, $open, null, self::POSTS) : $page;
    }
}
