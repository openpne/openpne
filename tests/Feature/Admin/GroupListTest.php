<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Groups\GroupListScreen;
use App\Admin\Items\GroupCategories;
use App\Admin\Settings\Screens\GroupSettings;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\AdminOperation;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventCommentImage;
use App\Models\GroupEventImage;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\GroupTopicCommentImage;
use App\Models\GroupTopicImage;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->actingAsAdmin();
    }

    public function test_groups_are_found_filtered_and_sorted(): void
    {
        $sports = GroupCategory::factory()->create(['name' => 'Sports', 'sort_order' => 2]);
        $music = GroupCategory::factory()->create(['name' => 'Music', 'sort_order' => 1]);
        $a = Group::factory()->create(['id' => 9100007, 'name' => 'Tanaka', 'group_category_id' => $sports, 'is_default' => true]);
        $b = Group::factory()->create(['id' => 91000070, 'name' => 'abe', 'group_category_id' => $music, 'is_default' => false]);
        GroupMember::factory()->count(2)->create(['group_id' => $b]);

        foreach ([
            [[], [$b, $a]],
            [['q' => 'TANAKA'], [$a]],
            [['q' => '９１００００７'], [$a]],
            [['category' => (string) $music->id], [$b]],
            [['default' => '1'], [$a]],
            [['default' => '0'], [$b]],
            [['sort' => 'name'], [$b, $a]],
            [['sort' => 'id'], [$a, $b]],
            [['sort' => 'members'], [$a, $b]],
            [['sort' => '-members'], [$b, $a]],
        ] as [$query, $found]) {
            $this->assertSame(array_map(fn (Group $group): int => $group->id, $found), array_column($this->rows($query), 'id'), json_encode($query));
        }
        $this->assertSame(['Music', 'Sports'], array_column($this->get(GroupListScreen::getUrl())->inertiaProps('list.filters.0.options'), 'label'));
    }

    public function test_a_row_names_who_runs_the_group_with_queries_that_do_not_grow(): void
    {
        $make = function (): void {
            $group = Group::factory()->create(['group_category_id' => GroupCategory::factory()->create(['name' => 'Sports'])]);
            foreach (['admin' => 'Akane', 'subAdmin' => 'Botan'] as $role => $name) {
                GroupMember::factory()->{$role}()->create(['group_id' => $group, 'member_id' => Member::factory()->create(['name' => $name])]);
            }
            GroupMember::factory()->create(['group_id' => $group]);
        };
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->rows();

            return count(DB::getQueryLog());
        };
        $make();
        $row = $this->rows()[0];
        $this->assertSame(['Sports', 'Akane', ['Botan'], 3], [$row['category'], $row['admin'], $row['subAdmins'], $row['members']]);

        $one = $count();
        $make();
        $make();
        $this->assertSame($one, $count());
    }

    public function test_it_leads_to_the_settings_and_the_categories(): void
    {
        $this->assertSame([GroupSettings::getUrl(), GroupCategories::getUrl()], array_column($this->get(GroupListScreen::getUrl())->inertiaProps('links'), 'url'));
    }

    public function test_an_edit_stores_what_was_changed_and_leaves_the_rest(): void
    {
        $category = GroupCategory::factory()->create();
        $group = Group::factory()->create(['name' => 'Hikers', 'description' => 'Set meanwhile', 'register_policy' => JoinPolicy::Open]);
        $url = GroupListScreen::getUrl().'/'.$group->id;
        $this->assertSame('Hikers', $this->get("{$url}/edit")->assertOk()->inertiaProps('values.name'));

        $this->post($url, [
            'name' => 'Climbers', 'group_category_id' => (string) $category->id, 'register_policy' => JoinPolicy::Approval->value,
            'topic_read_access' => TopicReadAccess::MembersOnly->value, 'topic_post_authority' => TopicPostAuthority::AdminsOnly->value,
        ])->assertSessionHasNoErrors()->assertRedirect(GroupListScreen::getUrl());

        $group->refresh();
        $this->assertSame(
            ['Climbers', 'Set meanwhile', $category->id, JoinPolicy::Approval, TopicReadAccess::MembersOnly, TopicPostAuthority::AdminsOnly],
            [$group->name, $group->description, $group->group_category_id, $group->register_policy, $group->topic_read_access, $group->topic_post_authority],
        );
        $this->assertSame([AdminOperationType::GroupUpdated, 'Climbers'], [AdminOperation::sole()->operation, AdminOperation::sole()->details['name']]);

        $this->post($url, ['group_category_id' => '', 'description' => ''])->assertSessionHasNoErrors();
        $this->assertSame([null, ''], [$group->refresh()->group_category_id, (string) $group->description]);
    }

    public function test_an_edit_goes_back_to_the_list_as_it_was(): void
    {
        $group = Group::factory()->create();
        $list = GroupListScreen::getUrl().'?page=2&q='.rawurlencode('山 &');
        $edit = $this->get(GroupListScreen::getUrl()."/{$group->id}/edit?page=2&q=".rawurlencode('山 &'));
        $this->assertSame($list, $edit->inertiaProps('list.url'));

        $save = $edit->inertiaProps('saveUrl');
        $this->post($save, ['name' => 'Climbers'])->assertRedirect($list);
        $this->from($save)->delete($save)->assertRedirect($list);
    }

    public function test_an_edit_that_changes_nothing_is_not_recorded(): void
    {
        $group = Group::factory()->create(['description' => '']);

        $this->post(GroupListScreen::getUrl().'/'.$group->id, ['name' => $group->name, 'description' => ''])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_an_edit_that_cannot_be_stored_is_refused_and_no_other_column_is_taken(): void
    {
        Group::factory()->create(['name' => 'Taken']);
        $group = Group::factory()->create();
        $url = GroupListScreen::getUrl().'/'.$group->id;

        foreach ([
            ['name' => ''], ['name' => 'Taken'], ['name' => str_repeat('a', 65)], ['name' => ['x']], ['description' => str_repeat('a', 65536)],
            ['group_category_id' => '999'], ['register_policy' => 'x'], ['register_policy' => ''], ['topic_read_access' => 'x'], ['topic_post_authority' => 'x'],
        ] as $bad) {
            $this->post($url, $bad)->assertSessionHasErrors(array_key_first($bad));
        }
        $this->post($url, ['description' => str_repeat('a', 65535), 'is_default' => true, 'file_id' => 5])->assertSessionHasNoErrors();
        $this->assertSame([65535, false, null], [strlen((string) $group->refresh()->description), $group->is_default, $group->file_id]);
    }

    public function test_the_automatic_joining_is_set_not_flipped_and_recorded_once(): void
    {
        $group = Group::factory()->create(['is_default' => false]);

        foreach ([[true, 1], [true, 1], [false, 2], [false, 2]] as [$default, $records]) {
            $this->post(route('admin.groups.default', $group), ['default' => $default])->assertRedirect();
            $this->assertSame($default, $group->refresh()->is_default);
            $this->assertDatabaseCount('admin_operations', $records);
        }
    }

    public function test_every_member_is_added_and_a_second_time_changes_nothing(): void
    {
        $group = Group::factory()->create();
        Member::factory()->count(2)->create();

        $this->post(route('admin.groups.members', $group))->assertSessionHas('status', '3 members added.');
        $this->post(route('admin.groups.members', $group))->assertSessionHas('status', '0 members added.');

        $this->assertSame(3, $group->members()->count());
        $this->assertSame([AdminOperationType::GroupMembersAdded, 3], [AdminOperation::sole()->operation, AdminOperation::sole()->details['count']]);
    }

    public function test_a_delete_takes_everything_in_the_group_with_its_files(): void
    {
        $group = Group::factory()->create(['name' => 'Hikers']);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $topicImage = GroupTopicImage::factory()->create(['post_id' => $topic->getKey()]);
        $topicComment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey()]);
        $topicCommentImage = GroupTopicCommentImage::factory()->create(['post_id' => $topicComment->getKey()]);

        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $eventImage = GroupEventImage::factory()->create(['post_id' => $event->getKey()]);
        $eventComment = GroupEventComment::factory()->create(['group_event_id' => $event->getKey()]);
        $eventCommentImage = GroupEventCommentImage::factory()->create(['post_id' => $eventComment->getKey()]);

        $files = [
            File::findOrFail($topicImage->file_id),
            File::findOrFail($topicCommentImage->file_id),
            File::findOrFail($eventImage->file_id),
            File::findOrFail($eventCommentImage->file_id),
        ];

        $this->from(GroupListScreen::getUrl().'?q=Hi')->delete(route('admin.groups.destroy', $group))->assertRedirect(GroupListScreen::getUrl().'?q=Hi');

        foreach ([$group, $topic, $event, ...$files] as $gone) {
            $this->assertModelMissing($gone);
        }
        $this->assertSame([AdminOperationType::ContentDeleted, 'Hikers', null], [AdminOperation::sole()->operation, AdminOperation::sole()->details['name'], AdminOperation::sole()->member_id]);
    }

    public function test_a_group_deleted_meanwhile_is_said_to_be_gone(): void
    {
        $group = Group::factory()->create();
        $url = GroupListScreen::getUrl().'/'.$group->id;
        $group->delete();

        foreach ([['GET', '/edit'], ['POST', ''], ['DELETE', ''], ['POST', '/default'], ['POST', '/members']] as [$method, $path]) {
            $this->from("{$url}/edit")->call($method, $url.$path)->assertRedirect(GroupListScreen::getUrl())->assertSessionHas('error');
        }
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_a_member_reaches_none_of_it(): void
    {
        $group = Group::factory()->create();
        $url = GroupListScreen::getUrl().'/'.$group->id;
        $this->signOutAdmin();
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get(GroupListScreen::getUrl())->assertForbidden();
        foreach ([['GET', '/edit'], ['POST', ''], ['DELETE', ''], ['POST', '/default'], ['POST', '/members']] as [$method, $path]) {
            $this->call($method, $url.$path)->assertForbidden();
        }
        $this->assertModelExists($group);
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(array $query = []): array
    {
        return $this->get(GroupListScreen::getUrl().'?'.http_build_query($query))->assertOk()->inertiaProps('list.rows');
    }

    public function test_closing_a_group_names_the_ai_accounts_whose_owner_is_not_in_it(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        GroupMember::factory()->create(['group_id' => $group, 'member_id' => Member::factory()->aiAccount(Member::factory()->create())->create(['name' => 'Helper'])]);

        $this->post(GroupListScreen::getUrl().'/'.$group->id, ['topic_read_access' => TopicReadAccess::MembersOnly->value])->assertRedirect();

        $this->assertStringContainsString('go on reading it: Helper. If', (string) session('status'));
    }
}
