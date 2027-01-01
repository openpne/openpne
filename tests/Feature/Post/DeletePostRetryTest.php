<?php

declare(strict_types=1);

namespace Tests\Feature\Post;

use App\Features\Post\Actions\DeletePost;
use App\Features\Post\PostKind;
use App\Models\Member;
use App\Models\Reaction;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use Tests\TestCase;

class DeletePostRetryTest extends TestCase
{
    // Only the outermost transaction is tried again, so the test may have none around it.
    use DatabaseMigrations;

    public function test_a_post_goes_with_what_hangs_on_it_when_a_deadlock_comes_after_its_row(): void
    {
        $deadlocks = 0;
        Event::listen(TransactionCommitting::class, static function () use (&$deadlocks): void {
            if ($deadlocks > 0) {
                $deadlocks--;
                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        foreach (PostKind::cases() as $kind) {
            if ($kind === PostKind::Message) {
                continue;
            }
            $post = $kind->model()::factory()->create()->fresh();
            DB::table('reactions')->insert(['reactable_type' => $kind->alias(), 'reactable_id' => $post->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'emoji' => '👍', 'created_at' => now()]);

            $deadlocks = 1;
            $this->assertTrue((new DeletePost)->purge($post));

            $this->assertSame(0, $deadlocks, $kind->name);
            $this->assertSame([0, 0], [$kind->rows()->count(), Reaction::query()->count()], $kind->name);
            $kind->parent()?->rows()->delete();
        }
    }
}
