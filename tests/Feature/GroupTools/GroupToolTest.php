<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTools;

use App\Features\Group\GroupRole;
use App\Features\GroupTools\Actions\PlaceTool;
use App\Features\GroupTools\Actions\WriteToolRecord;
use App\Features\GroupTools\MiniAppSamples;
use App\Features\GroupTools\ToolPlacement;
use App\Models\Group;
use App\Models\GroupTool;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupToolTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $author;

    private Member $other;

    private GroupTool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        app(SnsSettingService::class)->put(Feature::GroupTools->settingKey(), true);
        $this->group = Group::factory()->create();
        [$this->admin, $this->author, $this->other] = Member::factory()->count(3)->create()->all();
        foreach ([[$this->admin, GroupRole::Admin], [$this->author, GroupRole::Member], [$this->other, GroupRole::Member]] as [$member, $role]) {
            $this->group->members()->create(['member_id' => $member->getKey(), 'role' => $role]);
        }
        $this->tool = $this->group->tools()->create(['member_id' => $this->author->getKey(), 'name' => 'Roster', 'html' => '<script>secretOfTheTool()</script>', 'html_changed_at' => now()]);
    }

    private function at(string $path = ''): string
    {
        return "/groups/{$this->group->getKey()}/tools{$path}";
    }

    private function ofTool(string $path = ''): string
    {
        return $this->at("/{$this->tool->getKey()}{$path}");
    }

    public function test_only_members_of_the_group_reach_a_tool(): void
    {
        $outsider = Member::factory()->create();
        foreach ([$this->at(), $this->at('/new'), $this->ofTool(), $this->ofTool('/records')] as $path) {
            $this->actingAs($this->other)->get($path)->assertOk();
            $this->actingAs($outsider)->get($path)->assertNotFound();
        }
        $this->actingAs($outsider)->postJson($this->ofTool('/records'), ['data' => '1'])->assertNotFound();
    }

    public function test_a_site_starts_without_tools(): void
    {
        app(SnsSettingService::class)->put(Feature::GroupTools->settingKey(), Feature::GroupTools->settingKey()->default());
        $this->actingAs($this->author)->get($this->ofTool())->assertNotFound();
    }

    public function test_a_tool_of_another_group_is_not_reached_by_way_of_ones_own(): void
    {
        $theirs = Group::factory()->create()->tools()->create(['name' => 'x', 'html' => '<p>x</p>', 'html_changed_at' => now()]);
        $this->actingAs($this->author)->get($this->at("/{$theirs->getKey()}"))->assertNotFound();
        $this->actingAs($this->author)->postJson($this->at("/{$theirs->getKey()}/records"), ['data' => '1'])->assertNotFound();
    }

    public function test_the_author_and_those_who_manage_the_group_change_and_delete_it(): void
    {
        $changed = ['name' => 'New', 'html' => '<p>new</p>'];
        $this->actingAs($this->other)->post($this->ofTool('/edit'), $changed)->assertNotFound();
        $this->actingAs($this->other)->post($this->ofTool('/delete'))->assertNotFound();
        $this->actingAs($this->author)->post($this->ofTool('/edit'), $changed)->assertRedirect();
        $this->assertSame('<p>new</p>', $this->tool->refresh()->html);
        $this->actingAs($this->admin)->post($this->ofTool('/restore'))->assertRedirect();
        $this->assertStringContainsString('secretOfTheTool', $this->tool->refresh()->html);
        $this->actingAs($this->admin)->post($this->ofTool('/delete'))->assertRedirect();
        $this->assertModelMissing($this->tool);
    }

    public function test_the_group_chooses_who_places_one(): void
    {
        $new = ['name' => 'Bill', 'html' => '<p>bill</p>'];
        $this->group->update(['tool_placement' => ToolPlacement::Managers]);
        $this->actingAs($this->author)->post($this->at(), $new)->assertNotFound();
        $this->actingAs($this->author)->get($this->ofTool())->assertOk();
        $this->actingAs($this->admin)->post($this->at(), $new)->assertRedirect();

        $this->group->update(['tool_placement' => ToolPlacement::Nobody]);
        $this->actingAs($this->admin)->post($this->at(), $new)->assertNotFound();
        $this->actingAs($this->author)->get($this->ofTool())->assertNotFound();
        $this->assertModelExists($this->tool);
    }

    public function test_a_change_made_on_an_older_record_is_refused(): void
    {
        $record = $this->actingAs($this->author)->postJson($this->ofTool('/records'), ['data' => '{"a":{}}'])->assertOk()->json('record');
        $this->assertSame('{"a":{}}', $record['data']);
        $path = $this->ofTool("/records/{$record['id']}");
        $this->actingAs($this->other)->postJson($path, ['data' => '2', 'version' => 1])->assertOk()->assertJsonPath('record.version', 2);
        $this->actingAs($this->author)->postJson($path, ['data' => '3', 'version' => 1])->assertConflict()->assertJson(['refused' => 'changed']);
        $this->actingAs($this->author)->postJson("{$path}/delete")->assertOk();
        $this->actingAs($this->other)->postJson($path, ['data' => '4', 'version' => 2])->assertConflict()->assertJson(['refused' => 'gone']);
    }

    public function test_dice_fall_as_the_site_throws_them_and_stay_so(): void
    {
        $thrown = $this->actingAs($this->author)->postJson($this->ofTool('/rolls'), ['count' => 3, 'sides' => 6, 'data' => '{"why":"x"}', 'roll' => ['faces' => [6, 6, 6]], 'faces' => [6, 6, 6]])->assertOk()->json('record');
        $this->assertSame(6, $thrown['roll']['sides']);
        $this->assertCount(3, $thrown['roll']['faces']);
        $this->assertSame([], array_filter($thrown['roll']['faces'], fn (int $face): bool => $face < 1 || $face > 6));

        $path = $this->ofTool("/records/{$thrown['id']}");
        $this->actingAs($this->admin)->postJson($path, ['data' => '1', 'version' => 1])->assertConflict()->assertJson(['refused' => 'rolled']);
        $this->actingAs($this->admin)->postJson("{$path}/delete")->assertConflict()->assertJson(['refused' => 'rolled']);
        $this->actingAs($this->other)->getJson($this->ofTool('/records'))->assertJsonPath('records.0.roll', $thrown['roll']);
        // A record that says it is a throw is none.
        $this->actingAs($this->author)->postJson($this->ofTool('/records'), ['data' => '{"roll":{"sides":6,"faces":[6]}}', 'roll' => '6:6'])->assertOk()->assertJsonPath('record.roll', null);

        foreach ([['count' => 0], ['count' => WriteToolRecord::MOST_DICE + 1], ['sides' => 1], ['sides' => WriteToolRecord::MOST_SIDES + 1]] as $wrong) {
            $this->actingAs($this->author)->postJson($this->ofTool('/rolls'), ['count' => 1, 'sides' => 6, 'data' => '1', ...$wrong])->assertUnprocessable();
        }
    }

    public function test_the_oldest_throws_make_way_and_no_other_record_does(): void
    {
        $kept = $this->tool->records()->create(['data' => '1', 'version' => 1]);
        $first = $this->tool->records()->create(['data' => '1', 'roll' => '6:1', 'version' => 1]);
        for ($i = 1; $i < WriteToolRecord::MOST_ROLLS; $i++) {
            $this->tool->records()->create(['data' => '1', 'roll' => '6:1', 'version' => 1]);
        }
        $this->actingAs($this->author)->postJson($this->ofTool('/rolls'), ['count' => 1, 'sides' => 6, 'data' => '1'])->assertOk();
        $this->assertModelMissing($first);
        $this->assertModelExists($kept);
        $this->assertSame(WriteToolRecord::MOST_ROLLS, $this->tool->records()->whereNotNull('roll')->count());
    }

    public function test_what_is_too_long_or_no_json_is_not_kept(): void
    {
        foreach ([json_encode(str_repeat('a', WriteToolRecord::MOST_BYTES_OF_ONE)), '{', ['a' => 1]] as $data) {
            $this->actingAs($this->author)->postJson($this->ofTool('/records'), ['data' => $data])->assertUnprocessable();
        }
        $this->assertSame(0, $this->tool->records()->count());
    }

    public function test_a_tool_and_its_records_outlive_the_members_who_wrote_them(): void
    {
        $this->actingAs($this->author)->postJson($this->ofTool('/records'), ['data' => '1'])->assertOk();
        $this->author->delete();
        $this->actingAs($this->other)->getJson($this->ofTool('/records'))->assertOk()->assertJsonPath('records.0.by', null);
        $this->actingAs($this->admin)->get($this->ofTool('/edit'))->assertOk();
    }

    /** The site's own page carries the tool as text in its props and never as markup; the frame carries none at all. */
    public function test_no_address_answers_with_a_tool_as_a_page(): void
    {
        foreach ([$this->ofTool(), $this->ofTool('/edit')] as $path) {
            $this->actingAs($this->author)->get($path)->assertOk()->assertDontSee('<script>secretOfTheTool()', false);
        }
        $this->assertStringNotContainsString('secretOfTheTool', (string) $this->actingAs($this->author)->get("/groups/{$this->group->getKey()}")->getContent());
    }

    public function test_the_frame_belongs_to_nobody_and_reaches_nothing(): void
    {
        $answer = $this->get('/tool-frame')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeaderMissing('Set-Cookie');
        $policy = (string) $answer->headers->get('Content-Security-Policy');
        foreach (["default-src 'none'", "connect-src 'none'", "frame-src 'none'", "form-action 'none'", "frame-ancestors 'self'", 'sandbox allow-scripts allow-forms'] as $part) {
            $this->assertStringContainsString($part, $policy);
        }
        $this->assertStringNotContainsString('allow-same-origin', $policy.$answer->getContent());
        $answer->assertSee('http-equiv="Content-Security-Policy"', false)->assertDontSee('{{--', false);
    }

    public function test_a_deleted_group_takes_its_tools_and_what_they_keep(): void
    {
        $this->actingAs($this->other)->postJson($this->ofTool('/records'), ['data' => '1'])->assertOk();
        $this->group->delete();
        $this->assertDatabaseCount('group_tools', 0);
        $this->assertDatabaseCount('group_tool_records', 0);
    }

    public function test_a_group_holds_only_so_many_tools(): void
    {
        for ($i = $this->group->tools()->count(); $i < PlaceTool::MOST_TOOLS; $i++) {
            $this->group->tools()->create(['name' => 'x', 'html' => 'x', 'html_changed_at' => now()]);
        }
        $this->actingAs($this->author)->post($this->at(), ['name' => 'One more', 'html' => '<p>x</p>'])->assertSessionHasErrors('name');
        $this->assertSame(PlaceTool::MOST_TOOLS, $this->group->tools()->count());
    }

    public function test_a_shipped_one_is_placed_as_it_is_and_told_apart_once_changed(): void
    {
        app()->setLocale('ja');
        $this->withSession(['locale' => 'ja']);
        foreach (MiniAppSamples::list() as ['key' => $key, 'name' => $name]) {
            $sample = MiniAppSamples::find($key);
            $this->assertNotNull($sample);
            $this->actingAs($this->author)->post($this->at(), ['name' => $name, 'html' => $sample['html'], 'sample' => $key])->assertSessionHasNoErrors();
            $placed = $this->group->tools()->where('sample', $key)->sole();
            $this->assertTrue($placed->is_as_shipped);
            // Past the limit of posts a minute, which all of them together would meet.
            $this->travel(61)->seconds();

            $at = $this->at("/{$placed->getKey()}");
            $this->post("{$at}/edit", ['name' => $name, 'html' => $sample['html'].'<p>mine</p>', 'sample' => null])->assertSessionHasNoErrors();
            $this->assertFalse($placed->refresh()->is_as_shipped);
            $this->assertSame($key, $placed->sample);

            $this->post("{$at}/restore", ['shipped' => true]);
            $this->assertTrue($placed->refresh()->is_as_shipped);
            $this->post("{$at}/restore");
            $this->assertFalse($placed->refresh()->is_as_shipped);
        }
    }

    public function test_a_program_of_ones_own_does_not_pass_for_a_shipped_one(): void
    {
        app()->setLocale('ja');
        $this->actingAs($this->author)->post($this->at(), ['name' => 'x', 'html' => '<p>mine</p>', 'sample' => 'duty'])->assertSessionHasNoErrors();
        $this->assertFalse($this->group->tools()->where('name', 'x')->sole()->is_as_shipped);
        $this->post($this->at(), ['name' => 'y', 'html' => '<p>mine</p>', 'sample' => '../ja/duty'])->assertSessionHasErrors('sample');
        $this->post($this->at(), ['name' => 'z', 'html' => '<p>mine</p>', 'is_as_shipped' => true]);
        $this->assertFalse($this->group->tools()->where('name', 'z')->sole()->is_as_shipped);
    }

    public function test_the_ways_to_add_one_are_for_who_may_add(): void
    {
        $outsider = Member::factory()->create();
        app()->setLocale('ja');
        foreach (['/new', '/new/duty', '/new/own'] as $path) {
            $this->actingAs($this->author)->withSession(['locale' => 'ja'])->get($this->at($path))->assertOk();
            $this->actingAs($outsider)->get($this->at($path))->assertNotFound();
        }
        $this->actingAs($this->author)->get($this->at('/new/nothing'))->assertNotFound();
    }
}
