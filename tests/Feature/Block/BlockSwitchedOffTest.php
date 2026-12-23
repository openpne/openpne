<?php

declare(strict_types=1);

namespace Tests\Feature\Block;

use App\Features\Block\Actions\BlockMember;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Switched off, blocking takes no new block, and one already made keeps working until its maker lifts it. */
class BlockSwitchedOffTest extends TestCase
{
    use RefreshDatabase;

    private const NOTE = 'so a block you lift cannot be put back';

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['Classic' => ['classic_only'], 'Modern' => ['modern_only']];
    }

    #[DataProvider('surfaces')]
    public function test_no_new_block_can_be_made(string $mode): void
    {
        config(['openpne.surface_mode' => $mode]);
        [$member, $target] = Member::factory()->count(2)->create()->all();
        $this->setSnsSetting(Feature::Block->settingKey(), false);

        $this->actingAs($member)->get("/block/add?id={$target->getKey()}")->assertNotFound();
        $this->actingAs($member)->post('/block/add', ['target_id' => $target->getKey()])->assertNotFound();

        $this->assertDatabaseCount('member_blocks', 0);
    }

    #[DataProvider('surfaces')]
    public function test_a_block_made_before_still_hides_its_maker_until_they_lift_it(string $mode): void
    {
        config(['openpne.surface_mode' => $mode]);
        [$member, $target] = [Member::factory()->create(), Member::factory()->create(['name' => 'Mallory'])];
        app(BlockMember::class)($member, $target);
        $this->setSnsSetting(Feature::Block->settingKey(), false);

        $this->actingAs($target)->get("/member/{$member->getKey()}")->assertNotFound();

        $this->actingAs($member)->get('/block/list')->assertOk()->assertSee('Mallory');
        $this->actingAs($member)->get("/block/remove/{$target->getKey()}")->assertOk();
        $this->actingAs($member)->post("/block/remove/{$target->getKey()}")->assertRedirect(route('block.list'));
        $this->actingAs($member)->get('/block/list')->assertOk();

        $this->actingAs($target)->get("/member/{$member->getKey()}")->assertOk();
    }

    public function test_classic_shows_the_list_without_the_form_and_says_a_lifted_block_is_final(): void
    {
        [$member, $target] = Member::factory()->count(2)->create()->all();
        app(BlockMember::class)($member, $target);

        $this->actingAs($member)->get('/block/list')->assertSee('id="block_add"', false)->assertDontSee(self::NOTE);
        $this->actingAs($member)->get("/block/remove/{$target->getKey()}")->assertDontSee(self::NOTE);

        $this->setSnsSetting(Feature::Block->settingKey(), false);

        $this->actingAs($member)->get('/block/list')->assertDontSee('id="block_add"', false)->assertSee(self::NOTE);
        $this->actingAs($member)->get("/block/remove/{$target->getKey()}")->assertSee(self::NOTE);
    }

    public function test_the_settings_lead_to_the_list_while_it_has_a_use(): void
    {
        [$member, $target] = Member::factory()->count(2)->create()->all();

        $this->assertListOffered($member, true);

        $this->setSnsSetting(Feature::Block->settingKey(), false);
        $this->assertListOffered($member, false);

        app(BlockMember::class)($member, $target);
        $this->assertListOffered($member, true);
        // Being blocked is not told to the one who is.
        $this->assertListOffered($target, false);
    }

    private function assertListOffered(Member $member, bool $offered): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $classic = $this->actingAs($member)->get('/member/config')->assertOk();
        $row = 'category=accessBlock';
        $offered ? $classic->assertSee($row, false) : $classic->assertDontSee($row, false);

        config(['openpne.surface_mode' => 'modern_only']);
        $this->actingAs($member)->get('/member/config')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('form.blockList', $offered));
    }
}
