<?php

namespace Tests\Feature\UploadFile;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class UploadFileWithdrawalLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    private const LOCK_WAIT = 1205;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_a_withdrawal_reaching_the_member_row_mid_upload_waits_for_it(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureUploadFileEnabled, '1');
        $member = Member::factory()->create();

        $outcome = null;
        DB::listen(function (QueryExecuted $query) use (&$outcome, $member): void {
            if ($outcome !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_starts_with($query->sql, 'insert into `member_uploads`')) {
                return;
            }
            $outcome = 'running';
            $outcome = $this->onSecondConnection(function () use ($member): string {
                try {
                    Member::whereKey($member->getKey())->lockForUpdate()->first();

                    return 'acquired';
                } catch (QueryException $e) {
                    return (int) ($e->errorInfo[1] ?? 0) === self::LOCK_WAIT ? 'waited' : throw $e;
                }
            });
        });

        $this->actingAs($member)->post('/files', ['file' => UploadedFile::fake()->create('notes.pdf', 3)])->assertRedirect();

        $this->assertSame('waited', $outcome);
    }
}
