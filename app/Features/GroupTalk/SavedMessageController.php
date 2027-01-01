<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\Post\PostAccess;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\ScrollMetadata;

class SavedMessageController extends Controller
{
    public function index(Request $request, SavedMessages $saved): InertiaResponse|RedirectResponse
    {
        // OpenPNE 3 had no such list, and Classic's talk has no way to put a message in it.
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.list_mine');
        }
        // Before the rows are read, so that a press in between counts as the later one.
        $asOf = SavedMessages::clock();
        $before = $request->query(StreamRequest::PARAM);
        $before = is_string($before) && ctype_digit($before) ? (int) $before : null;
        ['rows' => $rows, 'next' => $next] = $saved->of($this->viewer(), $before, StreamRequest::rows($request, SavedMessages::PER_PAGE));

        return Inertia::render('group/saved', [
            'messages' => Inertia::scroll(
                fn (): array => ['data' => $rows->map(GroupMessageSerializer::savedEntry(...))->all()],
                metadata: new ScrollMetadata(StreamRequest::PARAM, null, $next, $before),
            ),
            'savedAsOf' => $asOf,
            'streamGeneration' => StreamProps::generation(),
        ]);
    }

    public function store(Group $group, GroupMessage $message, SavedMessages $saved): JsonResponse
    {
        $this->authorizeRead($group, $message);
        $saved->save($this->viewer(), $message);

        return response()->json(['saved' => true, 'at' => SavedMessages::clock()]);
    }

    public function delete(Group $group, GroupMessage $message, SavedMessages $saved): JsonResponse
    {
        $this->authorizeRead($group, $message);
        $saved->forget($this->viewer(), $message);

        return response()->json(['saved' => false, 'at' => SavedMessages::clock()]);
    }

    private function authorizeRead(Group $group, GroupMessage $message): void
    {
        abort_unless($message->group_id === $group->getKey(), 404);
        abort_unless(PostAccess::canViewBoard($group, $this->viewer()), 404);
    }
}
