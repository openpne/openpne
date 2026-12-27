<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupTools\Actions\PlaceTool;
use App\Features\GroupTools\Actions\WriteToolRecord;
use App\Features\GroupTools\Serializers\GroupToolSerializer;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupTools\GroupToolRequest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTool;
use App\Models\GroupToolRecord;
use App\Models\Member;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Modern only, as OpenPNE 3 had none. */
class GroupToolController extends Controller
{
    /** What a tool is told of the group's members, at most. */
    private const MOST_MEMBERS = 500;

    public function index(Request $request, Group $group): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupToolAccess::canUse($group, $viewer), 404);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        return Inertia::render('group/tools/index', [
            ...$this->place($group),
            'tools' => GroupToolSerializer::rows($group, $viewer),
            'canPlace' => GroupToolAccess::canPlace($group, $viewer),
        ]);
    }

    public function show(Request $request, Group $group, int $tool): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        $found = $this->find($group, $tool);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        return Inertia::render('group/tools/show', [
            ...$this->place($group),
            'tool' => [...GroupToolSerializer::row($found), 'html' => $found->html, 'isAsShipped' => $found->is_as_shipped],
            'recordCount' => $found->records()->count(),
            'canChange' => GroupToolAccess::canChange($found, $viewer),
            'canDelete' => GroupToolAccess::canDelete($found, $viewer),
            ...$this->people($group),
        ]);
    }

    /** The shipped ones to choose from; in a language that has none, making one is all there is. */
    public function create(Group $group): Response
    {
        abort_unless(GroupToolAccess::canPlace($group, $this->viewer()), 404);
        $samples = MiniAppSamples::list();

        return $samples === [] ? $this->make($group) : Inertia::render('group/tools/choose', [...$this->place($group), 'samples' => $samples]);
    }

    public function sample(Group $group, string $sample): Response
    {
        abort_unless(GroupToolAccess::canPlace($group, $this->viewer()), 404);
        $found = MiniAppSamples::find($sample);
        abort_if($found === null, 404);

        return Inertia::render('group/tools/sample', [...$this->place($group), 'sample' => $found, 'me' => $this->me()]);
    }

    public function make(Group $group): Response
    {
        abort_unless(GroupToolAccess::canPlace($group, $this->viewer()), 404);

        return Inertia::render('group/tools/form', [...$this->place($group), 'tool' => null, 'wishes' => [], 'brief' => $this->brief(), ...$this->people($group)]);
    }

    public function edit(Group $group, int $tool): Response
    {
        $found = $this->find($group, $tool);
        abort_unless(GroupToolAccess::canChange($found, $this->viewer()), 404);

        return Inertia::render('group/tools/form', [
            ...$this->place($group),
            'tool' => [...GroupToolSerializer::row($found), 'html' => $found->html, 'hasPrevious' => $found->previous_html !== null, 'canBeAsShipped' => ! $found->is_as_shipped && $found->sample !== null && MiniAppSamples::find($found->sample) !== null],
            'wishes' => $found->sample === null ? [] : (MiniAppSamples::find($found->sample)['wishes'] ?? []),
            'brief' => $this->brief(),
            ...$this->people($group),
        ]);
    }

    public function store(GroupToolRequest $request, Group $group, PlaceTool $place): RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupToolAccess::canPlace($group, $viewer), 404);
        $tool = $place($group, $viewer, $request->validated());

        return redirect()->route('group.tools.show', [$group, $tool])->with('status', __('The mini app was added.'));
    }

    public function update(GroupToolRequest $request, Group $group, int $tool): RedirectResponse
    {
        $viewer = $this->viewer();
        $found = $this->find($group, $tool);
        abort_unless(GroupToolAccess::canChange($found, $viewer), 404);
        $found->fill($request->safe()->only(['name', 'html']));
        if ($found->isDirty('html')) {
            $found->fill(['previous_html' => $found->getOriginal('html'), 'html_changed_at' => now(), 'is_as_shipped' => MiniAppSamples::ships($found->sample, $found->html)]);
        }
        if ($found->isDirty()) {
            $found->fill(['editor_id' => $viewer->getKey()])->save();
        }

        return redirect()->route('group.tools.show', [$group, $found])->with('status', __('The mini app was changed.'));
    }

    /** To before the last change, where pressing again goes forward again, or to how it shipped. */
    public function restore(Request $request, Group $group, int $tool): RedirectResponse
    {
        $viewer = $this->viewer();
        $found = $this->find($group, $tool);
        abort_unless(GroupToolAccess::canChange($found, $viewer), 404);
        $html = $request->boolean('shipped') ? (MiniAppSamples::find((string) $found->sample)['html'] ?? null) : $found->previous_html;
        if ($html !== null) {
            $found->update(['html' => $html, 'previous_html' => $found->html, 'html_changed_at' => now(), 'editor_id' => $viewer->getKey(), 'is_as_shipped' => MiniAppSamples::ships($found->sample, $html)]);
        }

        return redirect()->route('group.tools.show', [$group, $found])->with('status', $request->boolean('shipped') ? __('The mini app is as it was at first.') : __('The mini app is as it was before the last change.'));
    }

    public function delete(Group $group, int $tool): RedirectResponse
    {
        $found = $this->find($group, $tool);
        abort_unless(GroupToolAccess::canDelete($found, $this->viewer()), 404);
        $found->delete();

        return redirect()->route('group.tools.index', $group)->with('status', __('The mini app was deleted.'));
    }

    /** All a tool keeps, or only that nothing is new where the page has the latest. */
    public function records(Request $request, Group $group, int $tool): JsonResponse
    {
        $found = $this->find($group, $tool);
        $version = $found->records_version;
        $isKnown = $request->query('seen') === (string) $version;

        return $this->answer([
            'version' => $version,
            'html' => $found->html_changed_at->getTimestamp(),
            'records' => $isKnown ? null : $found->records()->with('member')->orderBy('id')->get()->map(self::record(...))->all(),
        ]);
    }

    public function addRecord(Request $request, Group $group, int $tool, WriteToolRecord $write): JsonResponse
    {
        return $this->written(fn (GroupTool $found): array => self::record($write->add($this->viewer(), $found, $this->data($request))), $group, $tool);
    }

    public function roll(Request $request, Group $group, int $tool, WriteToolRecord $write): JsonResponse
    {
        $asked = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:'.WriteToolRecord::MOST_DICE],
            'sides' => ['required', 'integer', 'min:2', 'max:'.WriteToolRecord::MOST_SIDES],
        ]);

        return $this->written(fn (GroupTool $found): array => self::record($write->roll($this->viewer(), $found, (int) $asked['count'], (int) $asked['sides'], $this->data($request))), $group, $tool);
    }

    public function changeRecord(Request $request, Group $group, int $tool, int $record, WriteToolRecord $write): JsonResponse
    {
        $seen = (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];

        return $this->written(fn (GroupTool $found): array => self::record($write->change($this->viewer(), $found, $record, $this->data($request), $seen)), $group, $tool);
    }

    public function deleteRecord(Group $group, int $tool, int $record, WriteToolRecord $write): JsonResponse
    {
        return $this->written(function (GroupTool $found) use ($write, $record): array {
            $write->remove($found, $record);

            return [];
        }, $group, $tool);
    }

    /** @param  Closure(GroupTool): array<string, mixed>  $write */
    private function written(Closure $write, Group $group, int $tool): JsonResponse
    {
        try {
            return $this->answer(['record' => $write($this->find($group, $tool))]);
        } catch (ToolException $e) {
            return $this->answer(['refused' => $e->getMessage()], 409);
        }
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }

    /** The JSON as text, so that nothing of the site turns it into something else on the way. */
    private function data(Request $request): string
    {
        $data = $request->input('data');
        if (! is_string($data) || strlen($data) > WriteToolRecord::MOST_BYTES_OF_ONE || ! json_validate($data)) {
            throw ValidationException::withMessages(['data' => 'too-large']);
        }

        return $data;
    }

    private function find(Group $group, int $tool): GroupTool
    {
        abort_unless(GroupToolAccess::canUse($group, $this->viewer()), 404);
        $found = $group->tools()->with(['member', 'editor'])->find($tool);
        abort_if($found === null, 404);

        return $found->setRelation('group', $group);
    }

    /** @return array<string, mixed> */
    private function place(Group $group): array
    {
        return ['group' => GroupSerializer::summary($group), 'openSections' => GroupPlace::openSections($group, $this->viewer())];
    }

    /**
     * What a tool may ask about people: names, which its author reads on the member list anyway.
     *
     * @return array{me: array{id: int, name: string}, people: list<array{id: int, name: string}>}
     */
    private function people(Group $group): array
    {
        return [
            'me' => $this->me(),
            'people' => $group->members()->with('member')->orderBy('id')->limit(self::MOST_MEMBERS)->get()
                ->map(fn (GroupMember $one): array => ['id' => (int) $one->member_id, 'name' => $one->member->name])->all(),
        ];
    }

    /** @return array{id: int, name: string} */
    private function me(): array
    {
        $viewer = $this->viewer();

        return ['id' => (int) $viewer->getKey(), 'name' => $viewer->name];
    }

    private function brief(): string
    {
        $file = resource_path('tool-brief/'.app()->getLocale().'.md');

        return File::get(is_file($file) ? $file : resource_path('tool-brief/en.md'));
    }

    /** @return array<string, mixed> */
    private static function record(GroupToolRecord $record): array
    {
        $by = $record->member;

        return [
            'id' => (int) $record->getKey(),
            'data' => $record->data,
            'roll' => $record->thrown(),
            'by' => $by instanceof Member ? ['id' => (int) $by->getKey(), 'name' => $by->name] : null,
            'at' => $record->updated_at->toIso8601String(),
            'version' => $record->version,
        ];
    }
}
