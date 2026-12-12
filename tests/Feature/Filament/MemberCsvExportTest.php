<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Auth\AdminEntry;
use App\Features\Member\Export\MemberCsv;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Services\CountryListService;
use App\Support\Visibility;
use Dom\HTMLDocument;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberCsvExportTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->admin = $this->createAdmin();
        // The entry mark's proof time is read to the second.
        $this->freezeSecond();
        $this->actingAsAdmin($this->admin);
        $this->captureSecurityLog();
    }

    public function test_everyone_comes_out_once_in_id_order_with_the_list_columns(): void
    {
        $members = Member::factory()->count(3)->create();
        $members[1]->forceFill(['is_login_rejected' => true])->save();

        $response = $this->export(['scope' => 'all'])->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment; filename=members-', (string) $response->headers->get('Content-Disposition'));
        $body = $response->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $body);

        $rows = $this->rows($body);
        $this->assertSame(['ID', 'Name', 'Email', 'Created At', 'Last login', 'Login rejected', 'Administrator', 'Two-factor authentication'], $rows[0]);
        $this->assertSame(
            [$this->admin->id, ...$members->pluck('id')->all()],
            array_map(intval(...), array_column(array_slice($rows, 1), 0)),
        );
        $this->assertSame([(string) $members[0]->id, $members[0]->name, $members[0]->email, $members[0]->created_at->format('Y-m-d H:i:s'), '', '0', '0', '0'], $rows[2]);
        $this->assertSame(['0', '1'], [$rows[1][5], $rows[1][6]]);
        $this->assertSame('1', $rows[3][5]);
    }

    public function test_rows_span_chunks_in_id_order_each_once(): void
    {
        $ids = Member::factory()->count(4)->create()->pluck('id')->prepend($this->admin->id)->all();

        $out = fopen('php://memory', 'w+b');
        $written = (new MemberCsv('en', chunk: 2))->write($out, Member::query()->orderByDesc('id'));
        rewind($out);

        $this->assertSame(5, $written);
        $this->assertSame($ids, array_map(intval(...), array_column(array_slice($this->rows((string) stream_get_contents($out)), 1), 0)));
    }

    public function test_a_range_bounds_the_ids_and_an_empty_end_runs_to_that_edge(): void
    {
        [$a, $b, $c] = Member::factory()->count(3)->create();

        $this->assertSame([$b->id], $this->exportedIds(['scope' => 'range', 'from' => (string) $b->id, 'to' => (string) $b->id]));
        $this->assertSame([$b->id, $c->id], $this->exportedIds(['scope' => 'range', 'from' => (string) $b->id, 'to' => '']));
        $this->assertSame([$this->admin->id, $a->id], $this->exportedIds(['scope' => 'range', 'to' => (string) $a->id]));
    }

    public function test_only_the_selected_ids_come_out_and_a_gone_one_drops_silently(): void
    {
        [$a, , $c] = Member::factory()->count(3)->create();

        $this->assertSame([$a->id, $c->id], $this->exportedIds(['scope' => 'selected', 'ids' => $c->id.','.$a->id.',999999']));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedRequests(): array
    {
        return [
            'no scope' => [[]],
            'an unknown scope' => [['scope' => 'everyone']],
            'a range with no ends' => [['scope' => 'range', 'from' => '', 'to' => '']],
            'a reversed range' => [['scope' => 'range', 'from' => '5', 'to' => '2']],
            'a range that is not a number' => [['scope' => 'range', 'from' => '1e3']],
            'a zero bound' => [['scope' => 'range', 'from' => '0']],
            'an array bound' => [['scope' => 'range', 'from' => ['1']]],
            'an empty selection' => [['scope' => 'selected', 'ids' => '']],
            'a malformed selection' => [['scope' => 'selected', 'ids' => '1,,2']],
            'a selection past the cap' => [['scope' => 'selected', 'ids' => implode(',', range(1, 1001))]],
            'an array scope' => [['scope' => ['all']]],
        ];
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function queryStringRequests(): array
    {
        return [
            'the scope' => ['?scope=all', []],
            'a range bound' => ['?from=1', ['scope' => 'range']],
            'the selection' => ['?ids=1', ['scope' => 'selected']],
        ];
    }

    #[DataProvider('queryStringRequests')]
    public function test_a_value_in_the_query_string_alone_is_ignored(string $query, array $body): void
    {
        $this->post(route('admin.members.export').$query, $body)->assertStatus(303);

        $this->assertSame([], $this->securityRecords());
    }

    #[DataProvider('refusedRequests')]
    public function test_a_bad_scope_returns_to_the_list_rather_than_exporting_everyone(array $body): void
    {
        $this->export($body)
            ->assertStatus(303)
            ->assertRedirect(route('filament.admin.resources.members.index'));

        $this->assertSame([], $this->securityRecords());
        Notification::assertNotified('Nothing was exported');
    }

    public function test_a_value_that_opens_like_a_formula_is_written_as_text(): void
    {
        $profile = $this->profile('+caption');
        foreach (['=SUM(1)', '－3', '@x', "\nline", "\tx", "\rx", '-3', '1-2'] as $value) {
            $member = Member::factory()->create(['name' => $value]);
            MemberProfile::factory()->create(['member_id' => $member->id, 'profile_id' => $profile->id, 'value' => $value]);
        }

        $rows = $this->rows($this->export(['scope' => 'all'])->streamedContent());

        $this->assertSame("'+caption", end($rows[0]));
        $guarded = ["'=SUM(1)", "'－3", "'@x", "'\nline", "'\tx", "'\rx", "'-3", '1-2'];
        $this->assertSame($guarded, array_column(array_slice($rows, 2), 1));
        $this->assertSame($guarded, array_map(fn (array $row) => end($row), array_slice($rows, 2)));
    }

    public function test_the_birthday_carries_its_year_whatever_the_member_shows(): void
    {
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date']);
        // A yearless date opens with a minus, so it takes the formula guard's apostrophe like any such value.
        $values = ['1990-04-05' => '1990-04-05', '0000-04-05' => "'--04-05", 'not a date' => ''];
        foreach (array_keys($values) as $value) {
            $member = Member::factory()->create();
            MemberProfile::factory()->create(['member_id' => $member->id, 'profile_id' => $birthday->id, 'value' => $value, 'visibility' => Visibility::Private]);
        }

        $rows = $this->rows($this->export(['scope' => 'all'])->streamedContent());

        $this->assertSame(array_values($values), array_map(fn (array $row) => end($row), array_slice($rows, 2)));
    }

    public function test_profile_values_read_as_on_the_profile_page_private_ones_included(): void
    {
        $text = $this->profile('Hobby', default: Visibility::Private);
        $checkbox = $this->profile('Pets', formType: 'checkbox');
        [$cat, $dog] = [$this->option($checkbox, 'Cat'), $this->option($checkbox, 'Dog')];
        $member = Member::factory()->create();
        MemberProfile::factory()->create(['member_id' => $member->id, 'profile_id' => $text->id, 'value' => 'chess', 'visibility' => Visibility::Private]);
        foreach ([$cat, $dog] as $option) {
            MemberProfile::factory()->create(['member_id' => $member->id, 'profile_id' => $checkbox->id, 'profile_option_id' => $option->id]);
        }

        $rows = $this->rows($this->export(['scope' => 'selected', 'ids' => (string) $member->id])->streamedContent());

        $this->assertSame(['Hobby', 'Pets'], array_slice($rows[0], 8));
        $this->assertSame(['chess', 'Cat, Dog'], array_slice($rows[1], 8));
    }

    public function test_the_two_factor_column_reads_as_the_list_does(): void
    {
        $passkey = Member::factory()->create();
        $passkey->passkeys()->create(['name' => 'key', 'credential_id' => Str::random(16), 'credential' => []]);
        $live = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($live, force: true);
        $live->forceFill(['two_factor_confirmed_at' => now()])->save();
        $unconfirmed = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($unconfirmed, force: true);

        $rows = $this->rows($this->export(['scope' => 'selected', 'ids' => "{$passkey->id},{$live->id},{$unconfirmed->id}"])->streamedContent());

        $this->assertSame(['1', '1', '0'], array_column(array_slice($rows, 1), 7));
    }

    public function test_a_finished_export_logs_its_start_and_end_without_addresses(): void
    {
        Member::factory()->count(2)->create();

        $this->export(['scope' => 'range', 'from' => '1'])->streamedContent();

        $started = $this->assertOneSecurityEvent('member.export_started');
        $completed = $this->assertOneSecurityEvent('member.export_completed');
        $this->assertSame(['range', '3', (string) $this->admin->id], [$started['scope'], $started['count'], $started['actor']]);
        $this->assertSame(['3', $started['export_id']], [$completed['count'], $completed['export_id']]);
        $this->assertStringNotContainsString('@', json_encode([$started, $completed]));
    }

    /** @return array<string, array{string, int, int}> */
    public static function refusingStreams(): array
    {
        return [
            'a refused byte-order mark alone' => ['first', 0, 0],
            'a refused row' => ['refuse', 3, 2],
            'a row taken in part' => ['short', 3, 2],
            'the last row taken in part' => ['short', 3, 4],
            'a refused flush with no member rows' => ['flush', 0, 2],
            'a refused flush after rows' => ['flush', 3, 2],
            'one refused flush between chunks' => ['flushonce', 3, 0],
        ];
    }

    #[DataProvider('refusingStreams')]
    public function test_a_stream_that_gives_way_midway_throws_rather_than_counting_the_file_whole(string $mode, int $members, int $whole): void
    {
        Member::factory()->count($members)->create();
        $stream = new class
        {
            public $context;

            public static string $mode = '';

            public static int $whole = 0;

            public static int $writes = 0;

            public static int $flushes = 0;

            public function stream_open(): bool
            {
                return true;
            }

            public function stream_write(string $data): int
            {
                $write = ++self::$writes;
                if (self::$mode === 'first') {
                    return $write === 1 ? 0 : strlen($data);
                }
                if ($write <= self::$whole || str_starts_with(self::$mode, 'flush')) {
                    return strlen($data);
                }

                // PHP retries a partial write, so "in part" means one byte and then nothing.
                return self::$mode === 'short' && $write === self::$whole + 1 ? 1 : 0;
            }

            public function stream_flush(): bool
            {
                return match (self::$mode) {
                    'flush' => false,
                    'flushonce' => ++self::$flushes > 1,
                    default => true,
                };
            }
        };
        $stream::$mode = $mode;
        $stream::$whole = $whole;
        $stream::$writes = 0;
        $stream::$flushes = 0;
        stream_wrapper_register('refusing', $stream::class);

        try {
            $this->expectException(\RuntimeException::class);
            (new MemberCsv('en', chunk: 1))->write(fopen('refusing://csv', 'wb'), Member::query()->whereKeyNot($this->admin->id));
        } finally {
            stream_wrapper_unregister('refusing');
        }
    }

    /** A row is built in memory only: on disk it would leave member data in the temp directory. */
    public function test_rows_are_built_in_memory_only(): void
    {
        $csv = new MemberCsv('en');
        $out = fopen('php://memory', 'w+b');
        $csv->write($out, Member::query());

        $this->assertSame('php://memory', (new \ReflectionProperty(MemberCsv::class, 'line'))->getValue($csv)->getPathname());
    }

    public function test_the_export_lifts_the_execution_time_limit(): void
    {
        set_time_limit(5);

        try {
            $this->export(['scope' => 'all'])->streamedContent();
            $this->assertSame('0', ini_get('max_execution_time'));
        } finally {
            set_time_limit(0);
        }
    }

    public function test_the_country_list_is_read_from_the_cache_once_per_request(): void
    {
        $reads = 0;
        Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $event) use (&$reads): void {
            $reads += str_starts_with($event->key, 'country_options.') ? 1 : 0;
        });

        foreach (range(1, 3) as $_) {
            app(CountryListService::class)->getName('JP', 'en');
        }

        $this->assertSame(1, $reads);
    }

    public function test_an_export_the_writer_gives_up_on_logs_only_its_start(): void
    {
        $this->app->bind(MemberCsv::class, fn () => new class('en') extends MemberCsv
        {
            public function write($out, Builder $members): int
            {
                throw new \RuntimeException('refused');
            }
        });

        $level = ob_get_level();
        try {
            $this->export(['scope' => 'all'])->streamedContent();
            $this->fail('The stream should have thrown.');
        } catch (\RuntimeException) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $this->assertOneSecurityEvent('member.export_started');
        $this->assertSame([], $this->securityRecords('member.export_completed'));
    }

    public function test_an_export_whose_file_is_never_written_logs_only_its_start(): void
    {
        $this->export(['scope' => 'all'])->assertOk();

        $this->assertOneSecurityEvent('member.export_started');
        $this->assertSame([], $this->securityRecords('member.export_completed'));
    }

    public function test_a_stale_proof_writes_nothing_and_goes_to_the_entry_and_back_to_the_list(): void
    {
        $this->travel(16)->minutes();

        $this->export(['scope' => 'all'])
            ->assertStatus(303)
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));

        $this->assertSame(route('filament.admin.resources.members.index'), session('url.intended'));
        $this->assertSame([], $this->securityRecords());
    }

    public function test_a_lapsed_entry_is_refused_outright(): void
    {
        session()->forget(AdminEntry::SESSION_KEY);

        $this->export(['scope' => 'all'])->assertForbidden();
        $this->assertSame([], $this->securityRecords());
    }

    public function test_a_mark_without_a_proof_time_is_never_fresh(): void
    {
        session()->forget(AdminEntry::SESSION_KEY.'.proven_at');

        $this->export(['scope' => 'all'])->assertRedirect(route('member.admin_entry', ['again' => 1]));
    }

    public function test_both_modals_refuse_to_open_on_a_stale_proof(): void
    {
        $member = Member::factory()->create();
        $this->travel(16)->minutes();

        Livewire::test(ListMembers::class)
            ->mountAction('export')
            ->assertActionNotMounted('export')
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));

        Livewire::test(ListMembers::class)
            ->selectTableRecords([$member->id])
            ->mountAction(TestAction::make('exportSelected')->table()->bulk())
            ->assertActionNotMounted(TestAction::make('exportSelected')->table()->bulk())
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));
    }

    public function test_the_selection_modal_form_exports_the_ticked_members_only(): void
    {
        [$a, , $c] = Member::factory()->count(3)->create();

        $page = Livewire::test(ListMembers::class)
            ->selectTableRecords([$c->id, $a->id])
            ->mountAction(TestAction::make('exportSelected')->table()->bulk());

        $this->assertSame([$a->id, $c->id], $this->idsOf($this->submitModalForm($page)));
    }

    /** Ticks survive paging, so without the cap a long selection would reach the export only to be refused as empty. */
    public function test_the_list_stops_ticking_at_the_export_cap(): void
    {
        $table = Livewire::test(ListMembers::class)->instance()->getTable();

        $this->assertSame(MemberCsv::MAX_SELECTED, $table->getMaxSelectableRecords());
    }

    public function test_the_list_modal_form_exports_everyone_unless_a_range_is_chosen(): void
    {
        $others = Member::factory()->count(2)->create();
        $page = Livewire::test(ListMembers::class)->mountAction('export');

        $this->assertSame([$this->admin->id, ...$others->pluck('id')], $this->idsOf($this->submitModalForm($page)));
        $this->assertSame([$others[1]->id], $this->idsOf($this->submitModalForm($page, 'range', ['from' => (string) $others[1]->id])));
    }

    private function export(array $body): TestResponse
    {
        return $this->post(route('admin.members.export'), $body);
    }

    /**
     * Posts the drawn form's own fields, with the given scope radio ticked (by default the one drawn checked); text inputs stay as drawn unless typed.
     *
     * @param  array<string, string>  $typed
     */
    private function submitModalForm(Testable $page, ?string $scope = null, array $typed = []): TestResponse
    {
        $content = $page->instance()->getMountedAction()->getModalContent();
        $document = HTMLDocument::createFromString('<!doctype html>'.($content instanceof Htmlable ? $content->toHtml() : (string) $content), LIBXML_NOERROR);
        $form = $document->querySelector('form');
        $this->assertSame('post', strtolower((string) $form?->getAttribute('method')));

        $fields = [];
        foreach ($form->querySelectorAll('input') as $input) {
            $name = (string) $input->getAttribute('name');
            if ($input->getAttribute('type') === 'radio') {
                $value = (string) $input->getAttribute('value');
                if ($scope === null ? $input->hasAttribute('checked') : $value === $scope) {
                    $fields[$name] = $value;
                }

                continue;
            }
            $fields[$name] = $typed[$name] ?? (string) $input->getAttribute('value');
        }
        $this->assertNotSame('', $fields['_token'] ?? '', 'the form carries its CSRF token');

        return $this->post((string) $form->getAttribute('action'), $fields);
    }

    /** @return list<int> */
    private function idsOf(TestResponse $response): array
    {
        return array_map(intval(...), array_column(array_slice($this->rows($response->streamedContent()), 1), 0));
    }

    /** @return list<int> */
    private function exportedIds(array $body): array
    {
        return array_map(intval(...), array_column(array_slice($this->rows($this->export($body)->streamedContent()), 1), 0));
    }

    /** @return list<list<string>> */
    private function rows(string $csv): array
    {
        $out = fopen('php://memory', 'w+b');
        fwrite($out, (string) preg_replace('/\A\x{FEFF}/u', '', $csv));
        rewind($out);
        $rows = [];
        while (($row = fgetcsv($out, escape: '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function profile(string $caption, Visibility $default = Visibility::Members, string $formType = 'input'): Profile
    {
        $profile = Profile::factory()->create(['form_type' => $formType, 'default_visibility' => $default, 'sort_order' => Profile::count()]);
        $profile->setTranslation('en', $caption);

        return $profile->fresh();
    }

    private function option(Profile $profile, string $label): ProfileOption
    {
        $option = ProfileOption::factory()->create(['profile_id' => $profile->id]);
        $option->setLabel('en', $label);

        return $option;
    }
}
