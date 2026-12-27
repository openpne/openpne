<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\Actions\DemoteSubAdmin;
use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;

/**
 * The markup of OpenPNE 3's opCommunityTopicPlugin, which a site's custom CSS and scripts hold on to:
 * its ids and classes, the order of the rows, the labels.
 */
class EventClassicPagesTest extends GroupEventTestCase
{
    private const string REQUIRED = '<strong>*</strong> is required field.';

    public function test_the_board(): void
    {
        $this->event(['name' => 'Stale', 'bumped_at' => '2026-06-04 13:44:00']);
        $fresh = $this->event(['name' => 'Fresh']);
        $this->comment($fresh, null);
        $this->comment($fresh, null);

        $response = $this->actingAs($this->joined())->withSession(['locale' => 'ja'])->get(route('group.events.index', $this->group))->assertOk();

        $response->assertSeeInOrder([
            'id="page_communityEvent_listCommunity"',
            'class="dparts buttonBox" id="communityEventList"',
            '<form action="'.route('group.events.new', $this->group).'" method="get">',
            'value="作成"',
            'id="communityEvent_board"',
            '<h3>イベント一覧</h3>',
            'class="pagerRelative"',
            '<dd><a href="'.route('group.events.show', $fresh).'">Fresh(2)</a></dd>',
            '<dt>2026年06月04日 13:44</dt>',
            'Stale(0)</a></dd>',
            'class="pagerRelative"',
        ], false);
        $response->assertDontSee('id="linkLine"', false);
    }

    public function test_the_list_of_the_joined_groups(): void
    {
        $event = $this->event(['name' => 'Counted']);
        $this->comment($event, null);
        $this->event(['group_id' => Group::factory()->create()->getKey(), 'name' => 'Elsewhere']);
        $this->actingAs($this->joined());

        $response = $this->get('/events')->assertOk()->assertDontSee('Elsewhere');
        $response->assertSeeInOrder([
            'id="page_communityEvent_recentlyEventList"',
            'class="dparts recentList"',
            'Recently Posted Group Events',
            'class="pagerRelative"',
            '<p class="number">1 - 1 of 1</p>',
            '<a href="'.route('group.events.show', $event).'">Counted(1)</a> (Hikers)',
            'class="pagerRelative"',
        ], false);

        $event->delete();
        $this->get('/events')->assertOk()->assertSee('Recently Posted Group Events')->assertSee('No events to show.')->assertDontSee('pagerRelative');
    }

    public function test_the_group_page_has_the_events_for_those_who_may_read_them(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->event(['name' => 'Box event']);

        $this->actingAs($this->joined())->get(route('group.show', $this->group))->assertOk()
            ->assertSee('Box event')->assertSee(route('group.events.index', $this->group), false);
        $this->actingAs(Member::factory()->create())->get(route('group.show', $this->group))->assertOk()->assertDontSee('Box event');
    }

    public function test_the_event_as_its_author_sees_it(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupEventCommentReply, true);
        $author = $this->joined();
        $event = $this->event([
            'member_id' => $author->getKey(), 'name' => 'Picnic', 'body' => 'Bring lunch.', 'area' => 'Online: https://example.com/room',
            'open_date' => '2026-10-20', 'open_time' => '07:05', 'open_date_comment' => 'Rain or shine', 'capacity' => 30,
        ]);
        $commenter = $this->joined(attributes: ['name' => 'Bea "B"']);
        foreach (range(1, 21) as $number) {
            $this->comment($event, $commenter, ['number' => $number, 'created_at' => '2026-03-04 12:34:00']);
        }

        $response = $this->actingAs($author)->withSession(['locale' => 'en'])->get(route('group.events.show', $event))->assertOk();

        $response->assertSeeInOrder([
            'id="page_communityEvent_show"',
            'class="dparts listBox" id="communityEvent"',
            '<h3>[Hikers] ',
            '<th>Writer</th>',
            '<th>Name</th>', '<td>Picnic</td>',
            '<th>Open date</th>', '07:05', 'Rain or shine',
            '<th>Area</th>', 'href="https://example.com/room"',
            '<th>Body</th>', 'Bring lunch.',
            '<th>Application deadline</th>',
            '<th>Capacity</th>', '30',
            '<th>Number of participants</th>',
            '</table>',
            // Edit after the box, deletion behind it.
            '<form action="'.route('group.events.edit', $event).'" method="get">',
            'value="Edit"',
            '<p class="number">',
            '<strong>21</strong>',
            '<a class="reply" href="#communityEvent_comment_form" data-comment-reply="#community_event_comment_body" data-number="21" data-name="'.e($commenter->name).'">Reply</a>',
            '<p class="number">',
            'js/classic-comment-reply.js',
            'id="communityEvent_comment_form"',
            self::REQUIRED,
            '<table>',
            '<label for="community_event_comment_body">Comment <strong>*</strong>',
            '<textarea id="community_event_comment_body" name="body"',
            '<label for="community_event_comment_photo_1_photo">Attachment 1</label>',
            '<ul id="community_event_comment_photo_1">',
            '<input type="file" name="images[]" id="community_event_comment_photo_1_photo"',
            '<ul id="community_event_comment_photo_2">',
            '<ul id="community_event_comment_photo_3">',
        ], false);
        $response->assertDontSee('eventBody', false)->assertDontSee(route('group.events.delete.show', $event), false);
    }

    public function test_the_event_as_those_who_do_not_edit_it_see_it(): void
    {
        $event = $this->event(['member_id' => $this->joined()->getKey()]);
        $comment = $this->comment($event, $event->member, ['created_at' => '2026-03-04 12:34:00']);
        $subAdmin = $this->joined(GroupRole::SubAdmin);
        $page = route('group.events.show', $event);

        // Delete in place of Edit; no Reply while the setting is off; OpenPNE 3's date on three lines.
        $this->actingAs($subAdmin)->withSession(['locale' => 'ja'])->get($page)->assertOk()
            ->assertSee('<form action="'.route('group.events.delete.show', $event).'" method="get">', false)
            ->assertDontSee(route('group.events.edit', $event), false)
            ->assertSee(route('group.events.comment.delete.show', $comment), false)
            ->assertSee('<dt>2026年<br />03月04日<br />12:34</dt>', false)
            ->assertDontSee('class="reply"', false)->assertDontSee('classic-comment-reply.js', false);

        app(DemoteSubAdmin::class)($this->joined(GroupRole::Admin), $this->group, $subAdmin);
        $this->get($page)->assertOk()->assertDontSee(route('group.events.delete.show', $event), false);

        $this->setSnsSetting(SnsSettingKey::GroupEventCommentReply, true);
        $this->actingAs(Member::factory()->create())->get($page)->assertOk()
            ->assertDontSee('class="reply"', false)->assertDontSee('communityEvent_comment_form', false);
    }

    public function test_the_forms_keep_openpne3s_rows_in_their_order(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey(), 'open_time' => '07:05', 'format' => BodyFormat::Op3]);
        $this->actingAs($author);

        $forms = [
            'new' => $this->get(route('group.events.new', $this->group))->assertSee('id="page_communityEvent_new"', false),
            'edit' => $this->get(route('group.events.edit', $event))->assertSee('id="page_communityEvent_edit"', false),
        ];
        foreach ($forms as $response) {
            $response->assertOk()->assertSeeInOrder([
                self::REQUIRED,
                '<table>',
                'for="community_event_name">Title <strong>*</strong>',
                'for="community_event_body">Body <strong>*</strong>',
                'for="community_event_open_date">Open date <strong>*</strong>',
                'for="community_event_open_time">Start time</label>',
                'for="community_event_open_date_comment">Open date comment</label>',
                'for="community_event_area">Area <strong>*</strong>',
                'for="community_event_application_deadline">Application deadline</label>',
                'for="community_event_capacity">Capacity</label>',
                '<ul id="community_event_photo_1">', '<ul id="community_event_photo_2">', '<ul id="community_event_photo_3">',
                '</table>',
                'class="operation"',
            ], false);
            $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="open_date_comment"[^>]*placeholder=/', (string) $response->getContent());
        }
        $forms['new']->assertSee('name="format"', false);
        // A body from OpenPNE 3 keeps its format, and the form says so instead of asking.
        $forms['edit']->assertSee('name="open_time" value="07:05"', false)->assertSee('OpenPNE 3')->assertDontSee('name="format"', false);
    }

    public function test_deleting_is_asked_about_first(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $author);
        $back = '<a href="'.route('group.events.show', $event).'" data-history-back>Back to previous page</a>';
        $this->actingAs($author);

        $this->get(route('group.events.delete.show', $event))->assertOk()
            ->assertSee('id="page_communityEvent_deleteConfirm"', false)->assertSee($back, false)->assertDontSee('Cancel');
        $this->get(route('group.events.comment.delete.show', $comment))->assertOk()
            ->assertSee('id="page_communityEventComment_deleteConfirm"', false)->assertSee($back, false)->assertDontSee('>Back</a>', false);
    }

    public function test_the_roster(): void
    {
        $event = $this->event();
        $event->participants()->attach($member = $this->joined());

        $this->actingAs($this->joined())->get(route('group.events.member_list', $event))->assertOk()->assertSeeInOrder([
            'id="page_communityEvent_memberList"',
            'class="pagerRelative"',
            '<tr class="photo">',
            '>'.e($member->name).' (0)</a>',
        ], false);
    }

    /** What the last release had answered under OpenPNE 3's address answers under it still, page and order with it. */
    public function test_openpne3s_addresses_lead_to_ours(): void
    {
        $event = $this->event();
        $comment = $this->comment($event, null);
        [$group, $id] = [$this->group->getKey(), $event->getKey()];
        $this->actingAs(Member::factory()->create());

        foreach ([
            "listCommunity/{$group}?page=3" => "/groups/{$group}/events?page=3",
            "new/{$group}" => "/groups/{$group}/events/new",
            "{$id}" => "/events/{$id}",
            // A stray ?event= does not stand in for the id in the path.
            "{$id}?event=999&page=2&order=asc" => "/events/{$id}?page=2&order=asc",
            "edit/{$id}" => "/events/{$id}/edit",
            "deleteConfirm/{$id}" => "/events/{$id}/delete",
            "{$id}/memberList?page=4" => "/events/{$id}/members?page=4",
            "comment/deleteConfirm/{$comment->getKey()}" => "/events/comments/{$comment->getKey()}/delete",
            'recentlyEventList?page=3' => '/events?page=3',
        ] as $theirs => $ours) {
            $this->get("/communityEvent/{$theirs}")->assertRedirect($ours);
        }
    }
}
