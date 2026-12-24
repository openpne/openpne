<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Queries\TalkNotifyExceptions;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\SnsSettingKey;

class TalkNotifyExceptionsTest extends TalkTestCase
{
    private function exceptions(): TalkNotifyExceptions
    {
        return app(TalkNotifyExceptions::class);
    }

    private function joins(Member $member, Group $group, ?string $level): void
    {
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'talk_notify_level' => $level,
        ]);
    }

    public function test_only_the_rooms_with_a_choice_are_listed_in_name_order(): void
    {
        $member = Member::factory()->create();
        $quiet = Group::factory()->create(['name' => 'Zither']);
        $loud = Group::factory()->create(['name' => 'Anvil']);
        $following = Group::factory()->create(['name' => 'Bellows']);

        $this->joins($member, $quiet, level: 'none');
        $this->joins($member, $loud, level: 'all');
        $this->joins($member, $following, level: null);

        $this->assertSame([
            ['id' => $loud->getKey(), 'name' => 'Anvil', 'level' => 'all'],
            ['id' => $quiet->getKey(), 'name' => 'Zither', 'level' => 'none'],
        ], ($this->exceptions())($member));
    }

    public function test_another_members_choice_is_not_listed(): void
    {
        $member = Member::factory()->create();
        $other = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Anvil']);

        $this->joins($other, $group, level: 'mentions');
        $this->joins($member, $group, level: null);

        $this->assertSame([], ($this->exceptions())($member));
    }

    public function test_the_list_is_empty_while_the_unit_is_off(): void
    {
        $member = Member::factory()->create();
        $this->joins($member, Group::factory()->create(['name' => 'Anvil']), level: 'mentions');

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);

        $this->assertSame([], ($this->exceptions())($member));
    }
}
