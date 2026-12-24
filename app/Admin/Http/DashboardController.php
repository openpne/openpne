<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Dashboard\Dashboard;
use App\Admin\Dashboard\FirstSteps;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Group\Actions\CreateDefaultGroup;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('dashboard', (new Dashboard)->toProps($request, $this->actor($request)));
    }

    public function createDefaultGroup(Request $request, CreateDefaultGroup $create, RecordAdminOperation $record): RedirectResponse
    {
        $actor = $this->actor($request);
        // Made, or groups switched off, since the page was opened: the step is gone with it.
        if (! FirstSteps::lacksDefaultGroup()) {
            return redirect(Dashboard::getUrl(), 303);
        }

        $name = $request->validate(
            ['name' => ['required', 'string', 'max:64', Rule::unique('groups', 'name')]],
            attributes: ['name' => __('Name')],
        )['name'];
        $group = $create($actor, $name);
        if ($group === null) {
            return redirect(Dashboard::getUrl(), 303);
        }
        $record(AdminOperationType::GroupMadeDefault, $actor, subject: AdminOperationSubject::Group, subjectId: (int) $group->getKey(), details: ['name' => $group->name]);

        return redirect(Dashboard::getUrl(), 303)->with('status', __('Saved'));
    }

    private function actor(Request $request): Member
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        return $actor;
    }
}
