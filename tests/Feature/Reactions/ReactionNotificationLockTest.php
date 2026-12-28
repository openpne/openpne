<?php

declare(strict_types=1);

namespace Tests\Feature\Reactions;

use App\Features\Reactions\Notifications\ReactionNotificationChannel;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Member;
use App\Models\Reaction;
use App\Models\TimelinePost;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Timeline\TimelineReactedNotification;
use App\Support\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** Two members get their first reaction at once: neither delivery may wait for the other, or they deadlock and one is lost. */
class ReactionNotificationLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        $this->setSnsSetting(Feature::Reactions->settingKey(), true);
        $this->setSnsSetting(Feature::Timeline->settingKey(), true);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_a_first_reaction_is_delivered_while_another_members_delivery_is_open(): void
    {
        [$one, $toOne] = $this->reacted();
        [$other, $toOther] = $this->reacted();
        $raced = false;

        // Between the open delivery's read of its row and its insert.
        DatabaseNotification::creating(function () use (&$raced, $other, $toOther): void {
            if (! $raced) {
                $raced = true;
                $this->onSecondConnection(fn () => app(ReactionNotificationChannel::class)->send($other, $toOther));
            }
        });

        app(ReactionNotificationChannel::class)->send($one, $toOne);

        $this->assertTrue($raced);
        $this->assertSame(1, $one->notifications()->count());
        $this->assertSame(1, $other->notifications()->count());
    }

    /** @return array{Member, TimelineReactedNotification} */
    private function reacted(): array
    {
        $post = TimelinePost::factory()->create();
        $reaction = Reaction::query()->forceCreate([
            'reactable_type' => 'timelinePost', 'reactable_id' => $post->getKey(),
            'member_id' => Member::factory()->create()->getKey(), 'emoji' => ReactionVocabulary::LIKE,
        ]);

        $notification = new TimelineReactedNotification((int) $reaction->getKey(), 'timelinePost', (int) $post->getKey(), (int) $reaction->member_id);
        $notification->id = (string) Str::uuid();

        return [$post->member, $notification];
    }
}
