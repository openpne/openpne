<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Groups\GroupListScreen;
use App\Admin\Operations\PanelActor;
use App\Admin\Operations\PanelOperationRecorder;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Group\Actions\AddAllMembers;
use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\SeatRemoval;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Support\SameOriginReferer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GroupsController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('groups', (new GroupListScreen)->toProps($request));
    }

    public function edit(Request $request, Group $group): Response
    {
        return Inertia::render('group-form', (new GroupListScreen)->editProps($group, (string) $request->getQueryString()));
    }

    public function update(Request $request, Group $group, PanelOperationRecorder $recorder): RedirectResponse
    {
        $values = $request->validate(GroupListScreen::rules($group), attributes: GroupListScreen::attributes());

        $readBefore = $group->topic_read_access;
        $recorder->editing($group);
        $group->update($values);
        $recorder->saved($group, created: false);
        $note = SeatRemoval::noteOnClosing($group, $readBefore);

        return redirect(GroupListScreen::listUrl((string) $request->getQueryString()), 303)->with('status', implode(' ', array_filter([__('Saved'), $note])));
    }

    public function destroy(Request $request, Group $group, PanelOperationRecorder $recorder, DeleteGroup $delete): RedirectResponse
    {
        $recorder->deleting($group, static fn () => $delete->purge($group));

        return redirect(self::list($request), 303)->with('status', __('Deleted.'));
    }

    /** Told which it is to be, so that a second press, or another administrator's, does not turn it back. */
    public function makeDefault(Request $request, Group $group, RecordAdminOperation $record): RedirectResponse
    {
        $default = (bool) $request->validate(['default' => ['required', 'boolean']])['default'];
        if (Group::whereKey($group->getKey())->where('is_default', ! $default)->update(['is_default' => $default]) === 1) {
            $record(
                $default ? AdminOperationType::GroupMadeDefault : AdminOperationType::GroupUnmadeDefault,
                PanelActor::current(),
                subject: AdminOperationSubject::Group,
                subjectId: (int) $group->getKey(),
                details: ['name' => $group->name],
            );
        }

        return redirect(self::list($request), 303)->with('status', __('Saved'));
    }

    public function addAllMembers(Request $request, Group $group, AddAllMembers $add, RecordAdminOperation $record): RedirectResponse
    {
        $added = $add($group);
        if ($added > 0) {
            $record(
                AdminOperationType::GroupMembersAdded,
                PanelActor::current(),
                subject: AdminOperationSubject::Group,
                subjectId: (int) $group->getKey(),
                details: ['name' => $group->name, 'count' => $added],
            );
        }

        return redirect(self::list($request), 303)->with('status', $added === 1 ? __('1 member added.') : __(':count members added.', ['count' => $added]));
    }

    /** For a group deleted since the page was shown. */
    public static function gone(Request $request): RedirectResponse
    {
        return redirect($request->isMethod('GET') ? GroupListScreen::getUrl() : self::list($request), 303)->with('error', __('This has already been deleted.'));
    }

    /** The list as it was searched, sorted and paged, also from the page of one group, whose address carries it and which may be gone. */
    private static function list(Request $request): string
    {
        $from = SameOriginReferer::or($request, GroupListScreen::getUrl());

        return GroupListScreen::listUrl((string) parse_url($from, PHP_URL_QUERY));
    }
}
