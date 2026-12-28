<?php

namespace App\Compat\Parities;

use App\Compat\CompatLevel as L;
use App\Compat\RouteMap;
use App\Compat\RouteParity;
use App\Compat\ScreenElement;
use App\Compat\ScreenStatus as S;

class GroupTopicRouteParity extends RouteParity
{
    protected string $module = 'communityTopic';

    public function maps(): array
    {
        return [
            new RouteMap('communityTopic_list_community', '/communityTopic/listCommunity/:id', 'group.topics.index', 'GET', op3Action: 'listCommunity'),
            new RouteMap('communityTopic_new', '/communityTopic/new/:id', 'group.topics.new', 'GET', op3Action: 'new'),
            new RouteMap('communityTopic_create', '/communityTopic/create/:id', 'group.topics.store', 'POST'),
            new RouteMap('communityTopic_show', '/communityTopic/:id', 'group.topics.show', 'GET', op3Action: 'show'),
            new RouteMap('communityTopic_edit', '/communityTopic/edit/:id', 'group.topics.edit', 'GET', op3Action: 'edit'),
            new RouteMap('communityTopic_update', '/communityTopic/update/:id', 'group.topics.update', 'POST'),
            new RouteMap('communityTopic_delete_confirm', '/communityTopic/deleteConfirm/:id', 'group.topics.delete.show', 'GET', op3Action: 'deleteConfirm'),
            new RouteMap('communityTopic_delete', '/communityTopic/delete/:id', 'group.topics.delete', 'POST'),
            new RouteMap('communityTopic_recently_topic_list', '/communityTopic/recentlyTopicList', 'group.topics.recent', 'GET', op3Action: 'recentlyTopicList'),
            new RouteMap('communityTopic_search', '/communityTopic/search/:id', 'group.board_search.in_group', 'GET', op3Action: 'search'),
            new RouteMap('communityTopic_search_all', '/communityTopic/search', 'group.board_search.topics', 'GET', op3Action: 'search'),
            // searchForm forwards to search, so the page it renders carries search's body id.
            new RouteMap('communityTopic_search_form', '/communityTopic/searchForm', 'group.board_search.form', 'GET', op3Action: 'search'),

            // communityTopicComment module (op3Module override).
            new RouteMap('communityTopic_comment_create', '/communityTopic/:id/comment/create', 'group.topics.comment.store', 'POST'),
            new RouteMap('communityTopic_comment_delete_confirm', '/communityTopic/comment/deleteConfirm/:id', 'group.topics.comment.delete.show', 'GET',
                op3Action: 'deleteConfirm', op3Module: 'communityTopicComment'),
            new RouteMap('communityTopic_comment_delete', '/communityTopic/comment/delete/:id', 'group.topics.comment.delete', 'POST'),
        ];
    }

    public function gaps(): array
    {
        return [
            'config_community_topic_notification_mail' => 'Per-community topic notification-mail opt-in; OpenPNE notification opt-outs are member-level, with no per-community toggle.',
        ];
    }

    public function compatRedirects(): array
    {
        // Every OpenPNE 3 /communityTopic/* GET URL: the canonical board moved under its group
        // (/groups/:id/topics) and the thread to a flat permalink (/topics/:id), so each is served
        // by a redirect (routes/web.php).
        return [
            '/communityTopic/listCommunity/:id' => 'group.topics.index',
            '/communityTopic/new/:id' => 'group.topics.new',
            '/communityTopic/:id' => 'group.topics.show',
            '/communityTopic/edit/:id' => 'group.topics.edit',
            '/communityTopic/deleteConfirm/:id' => 'group.topics.delete.show',
            '/communityTopic/comment/deleteConfirm/:id' => 'group.topics.comment.delete.show',
            '/communityTopic/recentlyTopicList' => 'group.topics.recent',
        ];
    }

    public function acknowledgesGlobalFallback(): bool
    {
        // communityTopic_nodefaults (/communityTopic/* → default/error) disables the global
        // /:module/:action fallback, so the named routes are the complete reachable set.
        return false;
    }

    public function screens(): array
    {
        return [
            // listCommunitySuccess.php → group-topic/index.blade.php
            'listCommunity' => [
                new ScreenElement('topic list (dl: last-activity datetime / name(count) link)', L::Two, S::Ported, 'listCommunitySuccess.php recentList dl > dt + dd', 'one dl per row: the last-comment datetime (bumped_at; OpenPNE 3 drew updated_at, which its cascade-save moved on comments and edits) in the dt, the name(count) link alone in the dd'),
                new ScreenElement('create-topic entry', L::Two, S::Ported, "op_include_parts('buttonBox', 'communityTopicList', button Create)", 'a buttonBox of its own with the Create submit'),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, "op_include_pager_navigation(\$pager, '@communityTopic_list_community')"),
                new ScreenElement('box heading', L::Three, S::Ported, 'listCommunitySuccess.php <h3>List of topics</h3>', 'List of %topics%'),
            ],
            // recentlyTopicListSuccess.php → group-topic/recent.blade.php
            'recentlyTopicList' => [
                new ScreenElement('topic list (dl: last-activity datetime / name(count) link)', L::Two, S::Ported, 'recentlyTopicListSuccess.php recentList dl > dt + dd', 'one dl per row: the last-comment datetime (bumped_at; OpenPNE 3 drew updated_at) in the dt, the untruncated name(count) link in the dd'),
                new ScreenElement('community name after the link', L::Two, S::Ported, "recentlyTopicListSuccess.php sprintf('%s (%s)', link, \$topic->getCommunity()->getName())"),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, "op_include_pager_navigation(\$pager, '@communityTopic_recently_topic_list?page=%d')"),
                new ScreenElement('box heading', L::Three, S::Ported, 'recentlyTopicListSuccess.php <h3>Recently Posted %Community% Topics</h3>', 'the gadget heading key, Recently Posted %Community% %Topics%'),
                new ScreenElement('empty state', L::Three, S::Partial, 'recentlyTopicListSuccess.php if ($pager->getNbResults()) around the whole box', 'the box stays with "No %topics% to show." (also on a page past the end), as the board does; OpenPNE 3 rendered no box at all'),
            ],
            // showSuccess.php + communityTopicComment/_list.php → group-topic/show.blade.php.
            'show' => [
                new ScreenElement('topicDetailBox article box', L::Two, S::Ported, 'showSuccess.php <div class="dparts topicDetailBox">'),
                new ScreenElement('article dl / dt / dd structure', L::Two, S::Ported, 'showSuccess.php dl > dt(datetime) + dd > div.title / div.name / div.body', 'dl > dt (stacked datetime) + dd > div.title / div.name / div.body > ul.photo + p.text (a Markdown body renders its own block instead of p.text)'),
                new ScreenElement('box heading "[community] %topic%"', L::Three, S::Ported, "showSuccess.php <h3>'['.\$group->getName().'] '.\$topicLabel</h3>", '[group name] %Topic%'),
                new ScreenElement('author link', L::Two, S::Ported, 'op_community_topic_link_to_member($communityTopic->getMember())'),
                new ScreenElement('created-at datetime', L::Three, S::Ported, "nl2br(op_format_date(created_at, 'XDateTimeJaBr'))", 'LocalizedDate; inline single-line'),
                new ScreenElement('article images (ul.photo, 120×120 linking to full size)', L::Two, S::Ported, '$communityTopic->getImages() ul.photo', 'the shared _images partial; each fetch is FilePolicy-gated by the board visibility'),
                new ScreenElement('article body line breaks + auto-link', L::Two, S::Ported, 'op_url_cmd(nl2br($communityTopic->getBody()))', 'x-user-text (BodyText)'),
                new ScreenElement('edit entry', L::Two, S::Ported, 'showSuccess.php div.operation > form > ul.button input Edit', 'div.operation > form (GET edit) > ul.button; deletion is reached from the edit screen, and a viewer who may delete but not edit (a sub-admin, whom OpenPNE 3 never let delete, or the owner of the AI account that wrote it) gets the same block with a Delete submit to the delete confirm page'),
                new ScreenElement('comment thread (number, author, delete)', L::One, S::Ported, "include_component('communityTopicComment', 'list')"),
                new ScreenElement('comment pagination + order toggle', L::Two, S::Ported, '_list.php op_include_pager_navigation (reversible), echoed above and below the comments', 'GroupTopicCommentThread: fixed size 20, older/newer above and below + latest/oldest toggle; drawn only from two pages up, where OpenPNE 3 printed the No. line on a single page too'),
                new ScreenElement('comment datetime', L::Three, S::Ported, "nl2br(op_format_date(created_at, 'XDateTimeJaBr'))", 'LocalizedDate::dateTimeLines; year / date / time stacked'),
                new ScreenElement('comment images', L::Three, S::Ported, '_list.php $comment->getImages() ul.photo'),
                new ScreenElement('comment body line breaks + auto-link', L::Three, S::Ported, 'op_url_cmd(nl2br($comment->getBody()))', 'x-user-text (BodyText)'),
                new ScreenElement('like / cancel like on each comment', L::Two, S::Ported, 'opLikePlugin opCommunityTopicPlugin.patch communityTopicComment/_list.php + web/js/like.js', "x-classic.reactions for those who may comment, as Modern offers it: the site's whole reaction vocabulary rather than the like alone; a working form without the script. The body carries it too, which OpenPNE 3 did not. The like/you-like wording is not drawn"),
                new ScreenElement('who liked list', L::Three, S::Partial, 'opLikePlugin like.js modal, 20 at a time with read-more', "as Modern's: the chip's tip names up to twenty and counts the rest, and a long touch lists them with profile links; needs the script, as it did in OpenPNE 3. The viewer's friends come first, where OpenPNE 3 listed the newest twenty in no reaction order"),
                new ScreenElement('friends who liked (up to five names)', L::Three, S::Ported, 'opLikePlugin like.js judgeFriend / totalShow', 'a line under the chips names the five of the viewer\'s friends who reacted latest, with any emoji, newest first as OpenPNE 3 did, each linked to the profile; drawn with the page, so it needs no script. The names are joined by commas without the さん honorific, and the others are counted by the chips rather than in the line'),
                new ScreenElement('reply (>>N) quote link', L::Three, S::Ported, '_list.php a.reply + SnsConfig op_community_topic_plugin_community_topic_comment_reply', 'a.reply on each comment while the viewer may comment, gated by the upgraded SnsSettingKey; classic-comment-reply.js appends >>N name to the box, the bare link jumps to the form'),
                new ScreenElement('comment post form + image upload', L::One, S::Ported, "op_include_form('formCommunityTopicComment', isMultipart)", 'textarea#community_topic_comment_body; x-classic.photo-rows under ul#community_topic_comment_photo_N; the button reads Post (ja 投稿する) where OpenPNE 3 used the form default Send (ja 送信)'),
                new ScreenElement('required-field markers', L::Three, S::Ported, "_partsForm.php mark_required_field + '%0% is required field.'", 'x-classic.required-mark in the label, x-classic.required-notice above the table'),
                new ScreenElement('community top-page line link', L::Two, S::Ported, "op_include_line('linkLine', link_to('community/home'))", '#linkLine to the community home, labelled [name] %Community% Top Page'),
            ],
            // newSuccess.php (PluginCommunityTopicForm) → group-topic/new.blade.php
            'new' => [
                new ScreenElement('title input', L::Two, S::Ported, 'PluginCommunityTopicForm name sfWidgetFormInput', 'input#community_topic_name'),
                new ScreenElement('body textarea', L::Two, S::Ported, 'BaseCommunityTopicForm body', 'textarea#community_topic_body; OpenPNE adds the shared body-format toggle'),
                new ScreenElement('image upload (×3)', L::Two, S::Ported, 'photo_1..3 embedded opCommunityTopicPluginImageForm, ul#community_topic_photo_N', 'x-classic.photo-rows: one labelled row per slot, the input inside ul#community_topic_photo_N'),
                new ScreenElement('post button', L::Two, S::Ported, "op_include_form('formCommunityTopic') button", 'relabelled from Send, with a Cancel link beside it'),
                new ScreenElement('required-field markers', L::Three, S::Ported, "_partsForm.php mark_required_field + '%0% is required field.'", 'x-classic.required-mark in the label, x-classic.required-notice above the table'),
            ],
            // editSuccess.php (same form as new) → group-topic/edit.blade.php
            'edit' => [
                new ScreenElement('title input', L::Two, S::Ported, 'PluginCommunityTopicForm name sfWidgetFormInput', 'input#community_topic_name'),
                new ScreenElement('body textarea', L::Two, S::Ported, 'BaseCommunityTopicForm body', 'textarea#community_topic_body; OpenPNE adds the shared body-format toggle'),
                new ScreenElement('existing image edit / delete', L::Two, S::Partial, 'communityTopic/_formEditImage.php (thumbnail + %input% + %delete%)', 'an occupied slot shows its photo and the remove checkbox, keyed by the slot number; OpenPNE 3 also swapped the photo in place from the same row, here that is a removal now and an upload into the freed slot'),
                new ScreenElement('new image upload (×3)', L::Two, S::Ported, 'photo_1..3 embedded opCommunityTopicPluginImageForm', 'x-classic.photo-rows: one labelled row per slot, the input inside ul#community_topic_photo_N'),
                new ScreenElement('save button', L::Two, S::Ported, "op_include_form('formCommunityTopic') button", 'relabelled from Send, with a Cancel link beside it'),
                new ScreenElement('delete-topic box', L::Two, S::Ported, "op_include_parts('buttonBox', 'toDelete')", 'GET form to the delete confirm page'),
                new ScreenElement('required-field markers', L::Three, S::Ported, "_partsForm.php mark_required_field + '%0% is required field.'", 'x-classic.required-mark in the label, x-classic.required-notice above the table'),
            ],
            // searchSuccess.php + _partsSearchResultList.php → group-topic/search.blade.php
            'search' => [
                new ScreenElement('search form (keyword / target / type)', L::Two, S::Ported, "op_include_form('searchCommunityTopic', PluginCommunityTopicSearchForm, method get)", 'the target row only with a group, as OpenPNE 3 unset it without an id; the type choices list the enabled boards only'),
                new ScreenElement('result list (name / community / body / updated)', L::Two, S::Partial, "op_include_parts('searchResultList', 'searchResultCommunityTopic')", 'x-classic.search-result-list; the date is the last comment (bumped_at), where OpenPNE 3 drew updated_at, and the photo links to the topic or event, where OpenPNE 3 filled the detail URL with the community id'),
                new ScreenElement('no-result box', L::Two, S::Ported, "op_include_box('searchCommunityTopicResult', message)"),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, 'op_include_pager_navigation($pager, $link_to_page, use_current_query_string)', 'the query string rides along, type and target included'),
                new ScreenElement('readable boards only', L::One, S::Ported, 'getSearchQuery andWhereIn(community_id, public ids + joined ids)', 'GroupTopicAccess::canViewBoard as a query; an event search follows it too, where OpenPNE 3 kept only public communities'),
            ],
            // deleteConfirmSuccess.php → group-topic/delete.blade.php
            'deleteConfirm' => [
                new ScreenElement('delete confirmation form', L::One, S::Ported, "op_include_form('deleteConfirmForm', \$form, title)", 'OpenPNE adds the question paragraph OpenPNE 3 left to the box title'),
                new ScreenElement('back-to-previous line', L::Three, S::Ported, "op_include_line('backLink', link_to_function(history.back()))", 'x-classic.history-back; the href falls back to the topic'),
            ],
            // communityTopicComment/deleteConfirmSuccess.php → group-topic/comment-delete.blade.php
            'communityTopicComment/deleteConfirm' => [
                new ScreenElement('delete confirmation form', L::One, S::Ported, "communityTopicComment/deleteConfirmSuccess.php op_include_form('deleteConfirmForm', \$form, url_for('communityTopic_comment_delete'))", 'the same dparts#deleteConfirmForm box, posting to group.topics.comment.delete; OpenPNE adds the question paragraph and a blockquote.commentPreview of the comment'),
                new ScreenElement('box heading (the question)', L::Three, S::Partial, "deleteConfirmSuccess.php title => 'Do you really delete this comment?'", 'headed "Delete the comment", with the question moved into a paragraph inside the box'),
                new ScreenElement('delete submit button', L::Two, S::Ported, '_partsForm.php div.operation > ul.moreInfo.button > li > input.input_submit', 'same markup and Delete label; the CSRF hidden field sits under the form tag rather than inside the button li'),
                new ScreenElement('back-to-previous line', L::Three, S::Ported, "op_include_line('backLink', link_to_function(history.back()))", 'x-classic.history-back; the href falls back to the topic'),
                new ScreenElement('form table', L::Three, S::Deferred, '_partsForm.php <table> (the confirm binds a bare sfForm, so the table holds no field row)', 'an empty table with nothing to style; single-action confirmations stay free-form (docs/internals/classic-compatibility.md, "Default skin"), as the topic delete confirm does'),
                new ScreenElement('deletable gate', L::Two, S::Ported, 'executeDeleteConfirm forward404Unless CommunityTopicComment::isDeletable (author, or CommunityTopic::isEditable)', 'GroupTopicAccess::canDeleteComment, which also admits a sub-admin and the owner of the AI account that wrote it (OpenPNE 3 did not); a Modern viewer is sent back to the topic, which confirms deletion inline'),
                new ScreenElement('post-delete redirect + flash', L::Two, S::Ported, "opCommunityTopicPluginTopicCommentActions::executeDelete redirect @communityTopic_show + flash 'The comment was deleted successfully.'", 'back to the topic with a status flash, reworded'),
            ],
        ];
    }
}
