<?php

declare(strict_types=1);

namespace App\Features\GroupWord;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupWord\GroupWordRequest;
use App\Models\Group;
use App\Models\GroupWord;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The words of a group. Read with its talk, whose first messages they quote, and written by whoever may speak there: a word is
 * the group's and not its writer's. Modern only.
 */
class GroupWordController extends Controller
{
    public function index(Request $request, Group $group): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupTalkAccess::canView($group, $viewer), 404);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        return Inertia::render('group/words', [
            'group' => GroupSerializer::summary($group),
            'words' => GroupWords::of($group, $viewer),
            'canWrite' => GroupTalkAccess::canPost($group, $viewer),
            'openSections' => GroupPlace::openSections($group, $viewer),
        ]);
    }

    /** Where a word was said first, looked up while it is being written. */
    public function said(Request $request, Group $group): JsonResponse
    {
        abort_unless(GroupTalkAccess::canPost($group, $this->viewer()), 404);
        $word = Str::trim((string) $request->validate(['word' => ['required', 'string', 'min:2', 'max:'.GroupWord::WORD_MAX]])['word']);

        return response()->json(GroupWords::said($group, $word))->header('Cache-Control', 'private, no-store');
    }

    public function store(GroupWordRequest $request, Group $group): RedirectResponse
    {
        if (GroupWord::query()->whereBelongsTo($group)->count() >= GroupWords::MOST) {
            throw ValidationException::withMessages(['word' => __('This %community% has as many words as it can keep.')]);
        }
        GroupWord::create([...$request->word(), 'group_id' => $group->getKey(), 'member_id' => $this->viewer()->getKey()]);

        return redirect()->route('group.words.index', $group, 303);
    }

    public function update(GroupWordRequest $request, Group $group, int $word): RedirectResponse
    {
        $found = GroupWord::query()->whereBelongsTo($group)->find($word)
            ?? throw ValidationException::withMessages(['word' => __('Someone has deleted this word.')]);
        $found->update($request->word());

        return redirect()->route('group.words.index', $group, 303);
    }

    /** One already gone is what was asked for. */
    public function delete(Group $group, int $word): RedirectResponse
    {
        abort_unless(GroupTalkAccess::canPost($group, $this->viewer()), 404);
        GroupWord::query()->whereBelongsTo($group)->whereKey($word)->delete();

        return redirect()->route('group.words.index', $group, 303);
    }
}
