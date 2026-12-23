<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Auth\AdminEntry;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\AdminEntryController;
use App\Features\Member\Export\MemberCsv;
use App\Filament\Resources\Members\MemberResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdministrator;
use App\Models\Member;
use App\Support\SecurityLog;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A plain POST rather than a Livewire action, which would buffer the whole file into its response.
 * Gated by the admin realm's EnsureAdministrator, plus the fresh proof the panel's riskiest actions ask (docs/internals/administrators.md, "The panel's entry").
 */
class MemberExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse|RedirectResponse
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        if (! AdminEntry::provenRecently($request->session(), $actor)) {
            EnsureAdministrator::returnTo(MemberResource::getUrl('index'));

            return redirect()->route('member.admin_entry', [AdminEntryController::AGAIN => 1], 303);
        }

        // The body alone: a value the form did not send must not come in from the query string.
        $scope = $request->post('scope');
        $scope = is_string($scope) ? $scope : '';
        $members = match ($scope) {
            'all' => Member::query(),
            'range' => self::range($request->post('from'), $request->post('to')),
            'selected' => self::selected($request->post('ids')),
            default => null,
        };
        if ($members === null) {
            return self::refuse($scope === 'selected' ? __('No members were selected.') : __('Enter the IDs as whole numbers, at least one of them, with the first no greater than the last.'));
        }

        $exportId = Str::random(16);
        $count = (clone $members)->count();
        SecurityLog::event('member.export_started', [
            'export_id' => $exportId, 'actor' => (int) $actor->getKey(), 'scope' => $scope, 'count' => $count,
        ]);
        app(RecordAdminOperation::class)(AdminOperationType::MembersExported, $actor, details: ['count' => $count]);

        $csv = app(MemberCsv::class, ['lang' => app()->getLocale() === 'ja' ? 'ja_JP' : 'en']);

        return response()->streamDownload(function () use ($csv, $members, $exportId, $actor): void {
            // A host's max_execution_time would otherwise cut a large file off mid-row with a 200 already sent.
            if (function_exists('set_time_limit')) {
                set_time_limit(0);
            }
            $out = fopen('php://output', 'wb');
            $written = $csv->write($out, $members);
            fclose($out);
            if (connection_aborted() === 1) {
                return;
            }

            SecurityLog::event('member.export_completed', ['export_id' => $exportId, 'actor' => (int) $actor->getKey(), 'count' => $written]);
        }, 'members-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return Builder<Member>|null */
    private static function range(mixed $from, mixed $to): ?Builder
    {
        $from = self::bound($from);
        $to = self::bound($to);
        if ($from === false || $to === false || ($from === null && $to === null) || ($from !== null && $to !== null && $from > $to)) {
            return null;
        }

        return Member::query()
            ->when($from !== null, fn (Builder $query) => $query->where('id', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('id', '<=', $to));
    }

    /** Null for an open end, false for anything but a positive whole number. */
    private static function bound(mixed $value): int|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1 ? (int) $value : false;
    }

    /** @return Builder<Member>|null */
    private static function selected(mixed $ids): ?Builder
    {
        if (! is_string($ids) || $ids === '' || strlen($ids) > MemberCsv::MAX_SELECTED * 19) {
            return null;
        }

        $parts = explode(',', $ids);
        if (count($parts) > MemberCsv::MAX_SELECTED) {
            return null;
        }
        foreach ($parts as $part) {
            if (preg_match('/\A[1-9][0-9]{0,17}\z/', $part) !== 1) {
                return null;
            }
        }

        return Member::query()->whereKey(array_map(intval(...), $parts));
    }

    private static function refuse(string $body): RedirectResponse
    {
        Notification::make()->title(__('Nothing was exported'))->body($body)->danger()->send();

        return redirect(MemberResource::getUrl('index'), 303);
    }
}
