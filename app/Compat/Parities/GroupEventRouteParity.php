<?php

namespace App\Compat\Parities;

use App\Compat\CompatLevel as L;
use App\Compat\RouteMap;
use App\Compat\RouteParity;
use App\Compat\ScreenElement;
use App\Compat\ScreenStatus as S;

class GroupEventRouteParity extends RouteParity
{
    protected string $module = 'communityEvent';

    public function maps(): array
    {
        return [
            new RouteMap('communityEvent_list_community', '/communityEvent/listCommunity/:id', 'group.events.index', 'GET', op3Action: 'listCommunity'),
            // The communityTopic module's search action, listing events.
            new RouteMap('communityEvent_search_all', '/communityEvent/search', 'group.board_search.events', 'GET', op3Action: 'search', op3Module: 'communityTopic'),
            new RouteMap('communityEvent_new', '/communityEvent/new/:id', 'group.events.new', 'GET', op3Action: 'new'),
            new RouteMap('communityEvent_create', '/communityEvent/create/:id', 'group.events.store', 'POST'),
            new RouteMap('communityEvent_show', '/communityEvent/:id', 'group.events.show', 'GET', op3Action: 'show'),
            new RouteMap('communityEvent_edit', '/communityEvent/edit/:id', 'group.events.edit', 'GET', op3Action: 'edit'),
            new RouteMap('communityEvent_update', '/communityEvent/update/:id', 'group.events.update', 'POST'),
            new RouteMap('communityEvent_delete_confirm', '/communityEvent/deleteConfirm/:id', 'group.events.delete.show', 'GET', op3Action: 'deleteConfirm'),
            new RouteMap('communityEvent_delete', '/communityEvent/delete/:id', 'group.events.delete', 'POST'),
            new RouteMap('communityEvent_memberList', '/communityEvent/:id/memberList', 'group.events.member_list', 'GET', op3Action: 'memberList'),
            new RouteMap('communityEvent_recently_event_list', '/communityEvent/recentlyEventList', 'group.events.recent', 'GET', op3Action: 'recentlyEventList'),

            // communityEventComment module (op3Module override).
            new RouteMap('communityEvent_comment_create', '/communityEvent/:id/comment/create', 'group.events.comment.store', 'POST'),
            new RouteMap('communityEvent_comment_delete_confirm', '/communityEvent/comment/deleteConfirm/:id', 'group.events.comment.delete.show', 'GET',
                op3Action: 'deleteConfirm', op3Module: 'communityEventComment'),
            new RouteMap('communityEvent_comment_delete', '/communityEvent/comment/delete/:id', 'group.events.comment.delete', 'POST'),
        ];
    }

    public function gaps(): array
    {
        return [];
    }

    public function compatRedirects(): array
    {
        // Every OpenPNE 3 /communityEvent/* GET URL: the canonical board moved under its group
        // (/groups/:id/events) and the event to a flat permalink (/events/:id), so each is served
        // by a redirect (routes/web.php).
        return [
            '/communityEvent/listCommunity/:id' => 'group.events.index',
            '/communityEvent/new/:id' => 'group.events.new',
            '/communityEvent/:id' => 'group.events.show',
            '/communityEvent/edit/:id' => 'group.events.edit',
            '/communityEvent/deleteConfirm/:id' => 'group.events.delete.show',
            '/communityEvent/:id/memberList' => 'group.events.member_list',
            '/communityEvent/comment/deleteConfirm/:id' => 'group.events.comment.delete.show',
            '/communityEvent/recentlyEventList' => 'group.events.recent',
        ];
    }

    public function acknowledgesGlobalFallback(): bool
    {
        // communityEvent_nodefaults (/communityEvent/* → default/error) disables the global
        // /:module/:action fallback, so the named routes are the complete reachable set.
        return false;
    }

    public function screens(): array
    {
        return [
            // The communityTopic search screen with type=event; its elements are inventoried there.
            'group.board_search.events' => [
                new ScreenElement('event results in the topic search screen', L::Two, S::Ported, 'communityTopic searchSuccess.php with type event (link_to_detail communityEvent/show)', 'group-topic/search.blade.php; GroupTopicRouteParity screens() search lists the elements'),
            ],
            // listCommunitySuccess.php → group-event/index.blade.php
            'listCommunity' => [
                new ScreenElement('event list (dl: last-activity datetime / name(count) link)', L::Two, S::Ported, 'listCommunitySuccess.php recentList dl > dt + dd', 'one dl per row: the last-comment datetime (bumped_at; OpenPNE 3 drew updated_at, which its cascade-save moved on comments and edits) in the dt, the name(count) link alone in the dd'),
                new ScreenElement('create-event entry', L::Two, S::Ported, "op_include_parts('buttonBox', 'communityEventList', button Create)", 'a buttonBox of its own with the Create submit'),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, "op_include_pager_navigation(\$pager, '@communityEvent_list_community')"),
                new ScreenElement('box heading', L::Three, S::Ported, 'listCommunitySuccess.php <h3>List of events</h3>', 'List of events'),
            ],
            // recentlyEventListSuccess.php → group-event/recent.blade.php
            'recentlyEventList' => [
                new ScreenElement('event list (dl: last-activity datetime / name(count) link)', L::Two, S::Ported, 'recentlyEventListSuccess.php recentList dl > dt + dd', 'one dl per row: the last-comment datetime (bumped_at; OpenPNE 3 drew updated_at) in the dt, the untruncated name(count) link in the dd'),
                new ScreenElement('community name after the link', L::Two, S::Ported, "recentlyEventListSuccess.php sprintf('%s (%s)', link, \$event->getCommunity()->getName())"),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, "op_include_pager_navigation(\$pager, '@communityEvent_recently_event_list?page=%d')"),
                new ScreenElement('box heading', L::Three, S::Ported, 'recentlyEventListSuccess.php <h3>Recently Posted %Community% Events</h3>', 'Recently Posted %Community% Events'),
                new ScreenElement('empty state', L::Three, S::Partial, 'recentlyEventListSuccess.php if ($pager->getNbResults()) around the whole box', 'the box stays with "No events to show." (also on a page past the end), as the board does; OpenPNE 3 rendered no box at all'),
            ],
            // showSuccess.php + communityEventComment/_list.php → group-event/show.blade.php.
            'show' => [
                new ScreenElement('event listBox', L::One, S::Ported, "op_include_parts('listBox', 'communityEvent')", 'the bare id communityEvent is OpenPNE 3\'s own, restored verbatim'),
                new ScreenElement('box heading "[community] Event"', L::Three, S::Ported, "showSuccess.php '['.\$group->getName().'] '.__('Event')", '[group name] Event'),
                new ScreenElement('writer row', L::Two, S::Ported, "\$list['Writer'] op_community_topic_link_to_member"),
                new ScreenElement('name row', L::Two, S::Ported, "\$list['Name'] = \$communityEvent->getName()", 'the Name row follows Writer'),
                new ScreenElement('open date + supplement row', L::Two, S::Ported, "\$list['Open date'] op_format_date('D') . getOpenDateComment()", 'the start time, which OpenPNE 3 had no field for, stands between the two when there is one'),
                new ScreenElement('area row (auto-link)', L::Two, S::Ported, "\$list['Area'] op_url_cmd(\$communityEvent->getArea())", 'x-user-text (BodyText), so a bare venue URL still autolinks'),
                new ScreenElement('body row (images + line breaks + auto-link)', L::Two, S::Ported, "\$list['Body'] ul.photo + nl2br(\$communityEvent->getBody())", 'a Body row in the table: ul.photo + the text'),
                new ScreenElement('application deadline row', L::Two, S::Ported, "\$list['Application deadline'] op_format_date('D')"),
                new ScreenElement('capacity row', L::Two, S::Ported, "\$list['Capacity'] = \$communityEvent->getCapacity()"),
                new ScreenElement('participant count row + member-list link', L::Two, S::Ported, "\$list['Count of Member'] + link_to('@communityEvent_memberList')"),
                new ScreenElement('edit entry', L::Two, S::Ported, 'showSuccess.php div.operation > form > ul.button input Edit', 'div.operation > form (GET edit) > ul.button after the box, as showSuccess.php placed it; deletion is reached from the edit screen, and a viewer who may delete but not edit (a sub-admin, whom OpenPNE 3 never let delete, or the owner of the AI account that wrote it) gets the same block with a Delete submit to the delete confirm page'),
                new ScreenElement('comment thread (number, author, delete)', L::One, S::Ported, "include_component('communityEventComment', 'list')"),
                new ScreenElement('comment pagination + order toggle', L::Two, S::Ported, '_list.php op_include_pager_navigation (reversible), echoed above and below the comments', 'GroupEventCommentThread: fixed size 20, older/newer above and below + latest/oldest toggle; drawn only from two pages up, where OpenPNE 3 printed the No. line on a single page too'),
                new ScreenElement('comment datetime', L::Three, S::Ported, "nl2br(op_format_date(created_at, 'XDateTimeJaBr'))", 'LocalizedDate::dateTimeLines; year / date / time stacked'),
                new ScreenElement('comment images', L::Three, S::Ported, '_list.php $comment->getImages() ul.photo'),
                new ScreenElement('comment body line breaks + auto-link', L::Three, S::Ported, 'op_url_cmd(nl2br($comment->getBody()))', 'x-user-text (BodyText)'),
                new ScreenElement('like / cancel like on each comment', L::Two, S::Ported, 'opLikePlugin opCommunityTopicPlugin.patch communityEventComment/_list.php + web/js/like.js', "x-classic.reactions for those who may comment, as Modern offers it: the site's whole reaction vocabulary rather than the like alone; a working form without the script. The body carries it too, which OpenPNE 3 did not. The like/you-like wording is not drawn"),
                new ScreenElement('who liked list', L::Three, S::Partial, 'opLikePlugin like.js modal, 20 at a time with read-more', "as Modern's: the chip's tip names up to twenty and counts the rest, and a long touch lists them with profile links; needs the script, as it did in OpenPNE 3. The viewer's friends come first, where OpenPNE 3 listed the newest twenty in no reaction order"),
                new ScreenElement('friends who liked (up to five names)', L::Three, S::Ported, 'opLikePlugin like.js judgeFriend / totalShow', 'a line under the chips names the five of the viewer\'s friends who reacted latest, with any emoji, newest first as OpenPNE 3 did, each linked to the profile; drawn with the page, so it needs no script. The names are joined by commas without the さん honorific, and the others are counted by the chips rather than in the line'),
                new ScreenElement('reply (>>N) quote link', L::Three, S::Ported, '_list.php a.reply + SnsConfig op_community_topic_plugin_community_event_comment_reply', 'a.reply on each comment while the viewer may comment, gated by the upgraded SnsSettingKey; classic-comment-reply.js appends >>N name to the box, the bare link jumps to the form'),
                new ScreenElement('RSVP buttons in the comment form', L::One, S::Ported, 'showSuccess.php input name=participate / cancel / comment, gated by isClosed, isExpired, isEventMember, isAtCapacity'),
                new ScreenElement('comment post form + image upload', L::One, S::Ported, 'showSuccess.php hand-written <form> around a lone .parts.form', 'textarea#community_event_comment_body; x-classic.photo-rows under ul#community_event_comment_photo_N'),
                new ScreenElement('required-field notice', L::Three, S::Ported, 'showSuccess.php hand-written "%0% is required field." line', 'x-classic.required-notice above the table; the label carries its star from the form class (PluginCommunityEventCommentForm), as OpenPNE 3 did'),
                new ScreenElement('community top-page line link', L::Two, S::Ported, "op_include_line('linkLine', link_to('community/home'))", '#linkLine to the community home, labelled [name] %Community% Top Page'),
            ],
            // newSuccess.php (PluginCommunityEventForm) → group-event/new.blade.php
            'new' => [
                new ScreenElement('title input', L::Two, S::Ported, 'PluginCommunityEventForm name sfWidgetFormInput', 'input#community_event_name; the fields keep their OpenPNE 3 ids (community_event_*), except the two dates, whose year / month / day parts are one native date input'),
                new ScreenElement('body textarea', L::Two, S::Ported, 'BaseCommunityEventForm body', 'textarea#community_event_body; OpenPNE adds the shared body-format toggle'),
                new ScreenElement('open date', L::Two, S::Partial, 'open_date opWidgetFormDate (month_format number, can_be_empty)', 'a native date input is kept on purpose; OpenPNE 3 drew a year input with month / day selects. The optional start time, new here, is a time input in the same cell'),
                new ScreenElement('open-date supplement input', L::Two, S::Ported, 'open_date_comment sfWidgetFormInput', 'its own labelled row after the open date'),
                new ScreenElement('area input', L::Two, S::Ported, 'area sfWidgetFormInput'),
                new ScreenElement('application deadline', L::Two, S::Partial, 'application_deadline opWidgetFormDate', 'a native date input is kept on purpose; OpenPNE 3 drew a year input with month / day selects'),
                new ScreenElement('capacity input', L::Two, S::Ported, 'capacity sfValidatorInteger (min 0)'),
                new ScreenElement('image upload (×3)', L::Two, S::Ported, 'photo_1..3 embedded opCommunityTopicPluginImageForm, ul#community_event_photo_N', 'x-classic.photo-rows: one labelled row per slot, the input inside ul#community_event_photo_N'),
                new ScreenElement('field order', L::Three, S::Ported, 'PluginCommunityEventForm setup() order: title, body, open date, supplement, area, deadline, capacity', 'title, body, open date, supplement, area, deadline, capacity, photos'),
                new ScreenElement('post button', L::Two, S::Ported, "op_include_form('formCommunityEvent') button", 'relabelled from Send, with a Cancel link beside it'),
                new ScreenElement('required-field markers', L::Three, S::Ported, "_partsForm.php mark_required_field + '%0% is required field.'", 'x-classic.required-mark in the label, x-classic.required-notice above the table'),
            ],
            // editSuccess.php (same form as new) → group-event/edit.blade.php
            'edit' => [
                new ScreenElement('event fields (title, body, open date + supplement, area, deadline, capacity)', L::Two, S::Partial, 'editSuccess.php formCommunityEvent (the create form)', 'one shared partial with the create screen, so its date inputs differ here too'),
                new ScreenElement('existing image edit / delete', L::Two, S::Partial, 'communityTopic/_formEditImage.php (thumbnail + %input% + %delete%)', 'an occupied slot shows its photo and the remove checkbox, keyed by the slot number; OpenPNE 3 also swapped the photo in place from the same row, here that is a removal now and an upload into the freed slot'),
                new ScreenElement('new image upload (×3)', L::Two, S::Ported, 'photo_1..3 embedded opCommunityTopicPluginImageForm', 'x-classic.photo-rows: one labelled row per slot, the input inside ul#community_event_photo_N'),
                new ScreenElement('save button', L::Two, S::Ported, "op_include_form('formCommunityEvent') button", 'relabelled from Send, with a Cancel link beside it'),
                new ScreenElement('delete-event box', L::Two, S::Ported, "op_include_parts('buttonBox', 'toDelete')", 'GET form to the delete confirm page'),
                new ScreenElement('required-field markers', L::Three, S::Ported, "_partsForm.php mark_required_field + '%0% is required field.'", 'x-classic.required-mark in the label, x-classic.required-notice above the table'),
            ],
            // deleteConfirmSuccess.php → group-event/delete.blade.php
            'deleteConfirm' => [
                new ScreenElement('delete confirmation form', L::One, S::Ported, "op_include_form('deleteConfirmForm', \$form, title)", 'OpenPNE adds the question paragraph OpenPNE 3 left to the box title'),
                new ScreenElement('back-to-previous line', L::Three, S::Ported, "op_include_line('backLink', link_to_function(history.back()))", 'x-classic.history-back; the href falls back to the event'),
            ],
            // memberListSuccess.php / memberListError.php → group-event/member-list.blade.php
            'memberList' => [
                new ScreenElement('participant grid (avatar, name + friend count)', L::Two, S::Ported, "op_include_parts('photoTable', 'communityEventMembersList')", 'x-classic.photo-table; getNameAndCount() renders as "name (N)"'),
                new ScreenElement('pager navigation', L::Two, S::Ported, 'photoTable pager + link_to_pager'),
                new ScreenElement('empty-list box', L::Three, S::Ported, "memberListError.php op_include_box('noMembers', 'Nobody joins this event.')"),
                new ScreenElement('back-to-previous line', L::Three, S::Partial, "memberListError.php op_include_line('backLink', link_to_function(history.back()))", 'a line box linking back to the event, on both the populated and the empty state; OpenPNE 3 had the JavaScript line on the empty state only'),
            ],
            // communityEventComment/deleteConfirmSuccess.php → group-event/comment-delete.blade.php
            'communityEventComment/deleteConfirm' => [
                new ScreenElement('delete confirmation form', L::One, S::Ported, "communityEventComment/deleteConfirmSuccess.php op_include_form('deleteConfirmForm', \$form, url_for('communityEvent_comment_delete'))", 'the same dparts#deleteConfirmForm box, posting to group.events.comment.delete; OpenPNE adds the question paragraph and a blockquote.commentPreview of the comment'),
                new ScreenElement('box heading (the question)', L::Three, S::Partial, "deleteConfirmSuccess.php title => 'Do you really delete this comment?'", 'headed "Delete the comment", with the question moved into a paragraph inside the box'),
                new ScreenElement('delete submit button', L::Two, S::Ported, '_partsForm.php div.operation > ul.moreInfo.button > li > input.input_submit', 'same markup and Delete label; the CSRF hidden field sits under the form tag rather than inside the button li'),
                new ScreenElement('back-to-previous line', L::Three, S::Ported, "op_include_line('backLink', link_to_function(history.back()))", 'x-classic.history-back; the href falls back to the event'),
                new ScreenElement('form table', L::Three, S::Deferred, '_partsForm.php <table> (the confirm binds a bare sfForm, so the table holds no field row)', 'an empty table with nothing to style; single-action confirmations stay free-form (docs/internals/classic-compatibility.md, "Default skin"), as the event delete confirm does'),
                new ScreenElement('deletable gate', L::Two, S::Ported, 'executeDeleteConfirm forward404Unless CommunityEventComment::isDeletable (author, or CommunityEvent::isEditable)', 'GroupEventAccess::canDeleteComment, which also admits a sub-admin and the owner of the AI account that wrote it (OpenPNE 3 did not); a Modern viewer is sent back to the event, which confirms deletion inline'),
                new ScreenElement('post-delete redirect + flash', L::Two, S::Ported, "opCommunityTopicPluginEventCommentActions::executeDelete redirect @communityEvent_show + flash 'The comment was deleted successfully.'", 'back to the event with a status flash, reworded; deleting a comment leaves the RSVP roster untouched, as in OpenPNE 3'),
            ],
        ];
    }
}
