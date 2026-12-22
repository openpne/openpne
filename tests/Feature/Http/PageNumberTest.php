<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PageNumberTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['/groups/%d/topics'])]
    #[TestWith(['/groups/%d/members'])]
    #[TestWith(['/topics'])]
    #[TestWith(['/member/search'])]
    public function test_a_page_past_any_list_is_the_first_page(string $path): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        GroupTopic::factory()->for($group)->for($member)->create();
        $url = sprintf($path, $group->getKey());

        $this->actingAs($member)->get($url.'?page='.PHP_INT_MAX)->assertOk();
    }

    public function test_the_board_shows_its_first_page_for_one_and_an_empty_one_past_its_last(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $group = Group::factory()->create();
        GroupTopic::factory()->for($group)->for($member)->create(['name' => 'the only topic']);
        $url = '/groups/'.$group->getKey().'/topics';

        $this->actingAs($member)->get($url.'?page='.PHP_INT_MAX)->assertSee('the only topic');
        $this->actingAs($member)->get($url.'?page=2')->assertOk()->assertDontSee('the only topic');
    }
}
