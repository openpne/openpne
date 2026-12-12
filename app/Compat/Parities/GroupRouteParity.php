<?php

namespace App\Compat\Parities;

use App\Compat\CompatLevel as L;
use App\Compat\RouteMap;
use App\Compat\RouteParity;
use App\Compat\ScreenElement;
use App\Compat\ScreenStatus as S;

class GroupRouteParity extends RouteParity
{
    protected string $module = 'community';

    protected function layouts(): array
    {
        // OpenPNE 3 community/home is layoutA (its view.yml): the community image box and member
        // grid fill the sidemenu, the pending-approval notice the top row.
        return ['group.show' => 'A'];
    }

    public function maps(): array
    {
        return [
            new RouteMap('community_home', '/community/:id', 'group.show', 'GET', op3Action: 'home'),
            new RouteMap('community_search', '/community/search', 'group.search', 'GET', op3Action: 'search'),
            // joinList is "groups this member belongs to"; ?id= shows another member's list.
            new RouteMap('community_joinlist', '/community/joinList', 'group.list_mine', 'GET', op3Action: 'joinlist'),
            new RouteMap('community_memberList', '/community/member/list', 'group.members', 'GET', op3Action: 'memberList'),

            // OpenPNE 3's one /community/edit serves new and edit by ?id= presence, so group.edit and
            // group.save each stay a single endpoint.
            new RouteMap('community_edit', '/community/edit', 'group.edit', 'GET', op3Action: 'edit'),
            new RouteMap('community_edit', '/community/edit', 'group.save', 'POST'),

            // join / quit / delete: one OpenPNE 3 route confirming on GET and running on POST, split
            // into a GET confirm + POST submit.
            new RouteMap('community_join', '/community/join', 'group.join.show', 'GET', op3Action: 'join'),
            new RouteMap('community_join', '/community/join', 'group.join', 'POST'),
            new RouteMap(null, null, 'group.join.cancel', 'POST'),
            new RouteMap('community_quit', '/community/quit', 'group.quit.show', 'GET', op3Action: 'quit'),
            new RouteMap('community_quit', '/community/quit', 'group.quit', 'POST'),
            new RouteMap('community_delete', '/community/delete/:id', 'group.delete.show', 'GET', op3Action: 'delete'),
            new RouteMap('community_delete', '/community/delete/:id', 'group.delete', 'POST'),

            // The management page must precede the pending queue below: both declare memberManage,
            // and screenMap() takes the first match, so the OpenPNE 3 screen has to win.
            new RouteMap('community_memberManage', '/community/member/manage/:id', 'group.members.manage', 'GET', op3Action: 'memberManage', note: 'The member-management page is fully ported: sub-admin appoint/demote, member removal, and admin-transfer request.'),
            new RouteMap(null, null, 'group.members.appoint.show', 'GET', op3Action: 'subAdminRequest', note: 'OpenPNE 3 nominated a sub-admin through a confirmation handshake; OpenPNE 4 appoints immediately (the upgrade drops pending nominations; the appointee gets a feed notification).'),
            new RouteMap(null, null, 'group.members.appoint', 'POST'),
            new RouteMap(null, null, 'group.members.demote.show', 'GET', op3Action: 'removeSubAdmin'),
            new RouteMap(null, null, 'group.members.demote', 'POST'),
            new RouteMap(null, null, 'group.members.drop.show', 'GET', op3Action: 'dropMember'),
            new RouteMap(null, null, 'group.members.drop', 'POST'),
            new RouteMap(null, null, 'group.members.transfer.show', 'GET', op3Action: 'changeAdminRequest', note: 'The nominee accepts or declines from a banner on the community home plus a feed notification — OpenPNE 4 has no confirmation center (OpenPNE 3 routed the decision through it).'),
            new RouteMap(null, null, 'group.members.transfer', 'POST'),
            new RouteMap(null, null, 'group.members.transfer.accept', 'POST'),
            new RouteMap(null, null, 'group.members.transfer.reject', 'POST'),
            new RouteMap(null, null, 'group.members.transfer.cancel', 'POST'),

            // Pending-member approval, OpenPNE 4-native (OpenPNE 3 approved joins from its confirmation
            // center); the queue borrows the management page's body id.
            new RouteMap(null, null, 'group.members.pending', 'GET', op3Action: 'memberManage'),
            new RouteMap(null, null, 'group.members.approve', 'POST'),
            new RouteMap(null, null, 'group.members.decline', 'POST'),
        ];
    }

    public function gaps(): array
    {
        return [
            'community_deleteImage' => 'Top-image upload and removal are ported into the edit form (a file field plus a remove checkbox), so the standalone /community/deleteImage/:id URL is not preserved.',
        ];
    }

    public function acknowledgesGlobalFallback(): bool
    {
        // No community_nodefaults route in OpenPNE 3, so /:module/:action stays reachable
        // (mobile smt* actions, deleteImage, memberManage all reach it that way).
        return true;
    }

    public function compatRedirects(): array
    {
        // The canonical moved to /groups/*, so the OpenPNE 3 /community/* GET URLs redirect (all but
        // deleteImage, which gaps() drops), and so do the OpenPNE 4-native /community/* shapes, which
        // have no OpenPNE 3 counterpart.
        return [
            '/community/:id' => 'group.show',
            '/community/search' => 'group.search',
            '/community/joinList' => 'group.list_mine',
            '/community/edit' => 'group.edit',
            '/community/join' => 'group.join.show',
            '/community/quit' => 'group.quit.show',
            '/community/delete/:id' => 'group.delete.show',
            '/community/member/list' => 'group.members',
            '/community/member/manage/:id' => 'group.members.manage',
            '/community/member/pending' => 'group.members.pending',
            '/community/member/appointSubAdmin' => 'group.members.appoint.show',
            '/community/member/demoteSubAdmin' => 'group.members.demote.show',
            '/community/member/drop' => 'group.members.drop.show',
            '/community/member/transferAdmin' => 'group.members.transfer.show',
            '/community/recent' => 'group.recent',
        ];
    }

    public function screens(): array
    {
        return [
            // homeSuccess.php (layoutA) + the six view.yml customizes opCommunityTopicPlugin and
            // opTimelinePlugin inject into it → group/show.blade.php + x-group.sidemenu
            'home' => [
                new ScreenElement('community image box (photo + name)', L::Two, S::Ported, "op_include_parts('memberImageBox', 'communityImageBox')", 'x-group.sidemenu: 180×180 photo, bare, over the getNameAndCount() caption'),
                new ScreenElement('member grid (3×3, admin crown)', L::Two, S::Ported, "op_include_parts('nineTable', 'friendList', crownIds)", 'x-gadget.nine-table; the name cell carries the friend count while the friend unit is on. The id friendList is OpenPNE 3\'s own copy-paste name for the community grid, restored verbatim'),
                new ScreenElement('roster links (Show all(N), Management member)', L::Two, S::Ported, "op_include_parts('nineTable', … 'moreInfo')"),
                new ScreenElement('pending-approval notice', L::Two, S::Ported, "op_include_parts('descriptionBox', 'informationAboutCommunity')"),
                new ScreenElement('community details listBox (name, category, created, member count)', L::One, S::Ported, "op_include_parts('listBox', 'communityHome')"),
                new ScreenElement('administrator + sub-administrator rows', L::Two, S::Ported, '$groupAdmin / $groupSubAdmins link_to member_profile'),
                new ScreenElement('description row (line breaks + auto-link)', L::Two, S::Ported, "op_url_cmd(nl2br(getConfig('description')))", 'x-user-text (BodyText); the row renders even when empty, as OpenPNE 3 did'),
                new ScreenElement('topic read / create authority rows', L::Two, S::Ported, 'getConfigs() public_flag + topic_authority'),
                new ScreenElement('register policy row', L::Two, S::Ported, 'getRawValue()->getRegisterPolicy()'),
                new ScreenElement('membership operations (edit / join / leave)', L::One, S::Ported, 'homeSuccess.php trailing <ul> link_to community_edit / community_join / community_quit', 'OpenPNE 4 adds a Pending members entry for the administrator (OpenPNE 3 approved joins from its confirmation center, which is not ported) and withholds Join from a pending applicant, whose OpenPNE 3 link only reached joinError.php'),
                new ScreenElement('recent topics list', L::Two, S::Ported, 'communityTopic/_communityTopicList.php tr.communityTopic ul.articleList', 'a communityHome table row again: last-comment date (bumped_at, where OpenPNE 3 drew updated_at), 36-width truncated title with comment count, More over a non-empty list, create link per authority'),
                new ScreenElement('recent events list', L::Two, S::Ported, 'communityEvent/_communityEventList.php tr.communityEvent ul.articleList', 'same shape as recent topics; the date is the last-comment date, not the open date'),
                new ScreenElement('opCommunityTopicPlugin stylesheet', L::Two, S::Ported, "_communityTopicList.php addStylesheet('/opCommunityTopicPlugin/css/communityTopic')", 'the screen pushes the link itself (layout pluginCss stack), mirroring the component-driven addStylesheet; the community module still declares none'),
                new ScreenElement('community timeline widget', L::Two, S::Partial, 'timeline/_timelineCommunity.php (opTimelinePlugin homeSuccess customize)', 'the slot holds a #groupTalk link box (box kind, "Go to talk") into the talk screen, which draws the OpenPNE 3 #communityTimeline box at the community timeline URL rather than inline on the home'),
                new ScreenElement('per-community notification-mail form', L::Two, S::Deferred, 'communityTopic/_configNotificationMail.php', 'OpenPNE 4 notification opt-outs are member-level, with no per-community toggle (config_community_topic_notification_mail is gapped in communityTopic)'),
                new ScreenElement('topic search form + link', L::Two, S::Ported, 'communityTopic/_topSearchForm.php + _searchFormLine.php', 'the link only, shown while the topic board is readable: homeSuccess.php declares op_top after the sidemenu customize that filled it, so OpenPNE 3 never drew the form'),
            ],
            // searchSuccess.php → group/search.blade.php
            'search' => [
                new ScreenElement('keyword + category search form', L::Two, S::Ported, "op_include_form('searchCommunity', \$filters, method get)", 'input#community_name and select#community_community_category_id, as the community[%s] filter name format drew them'),
                new ScreenElement('create-a-community link', L::Two, S::Ported, "searchSuccess.php moreInfo link_to('@community_edit')"),
                new ScreenElement('search results (thumbnail, name / member count / description, detail link)', L::Two, S::Ported, "op_include_parts('searchResultList', 'searchCommunityResult')", 'x-classic.search-result-list; the id keeps OpenPNE 3\'s spelling'),
                new ScreenElement('pager navigation', L::Two, S::Ported, 'searchResultList pager + link_to_page'),
                new ScreenElement('empty-results box', L::Three, S::Ported, "op_include_box('searchCommunityResult', 'Your search queries did not match any %community%.')"),
                new ScreenElement('topic search link', L::Two, S::Ported, 'communityTopic/_topicSearchLink.php (searchSuccess customize)'),
            ],
            // joinlistSuccess.php / joinlistError.php → group/list.blade.php
            'joinlist' => [
                new ScreenElement('community grid (photo, name + member count)', L::Two, S::Ported, "op_include_parts('photoTable', 'communityList')", 'x-classic.photo-table; getNameAndCount() renders as "name (N)"'),
                new ScreenElement('admin crown badge', L::Three, S::Ported, 'joinlistSuccess.php crownIds'),
                new ScreenElement('pager navigation', L::Two, S::Ported, 'photoTable pager + link_to_pager'),
                new ScreenElement('empty-list box', L::Three, S::Ported, "joinlistError.php op_include_box('noJoinCommunity')"),
            ],
            // memberListSuccess.php → group/members.blade.php
            'memberList' => [
                new ScreenElement('member grid (avatar, name + friend count)', L::Two, S::Ported, "op_include_parts('photoTable', 'communityMembersList')", 'x-classic.photo-table; getNameAndCount() renders as "name (N)"'),
                new ScreenElement('admin crown badge', L::Three, S::Ported, 'memberListSuccess.php crownIds', 'the administrator only; OpenPNE 3 crowns no sub-admin here'),
                new ScreenElement('pager navigation', L::Two, S::Ported, 'photoTable pager + link_to_pager'),
            ],
            // editSuccess.php (CommunityForm + CommunityConfigForm + CommunityFileForm) →
            // group/edit.blade.php
            'edit' => [
                new ScreenElement('one form for create and edit', L::Two, S::Ported, 'editSuccess.php $communityForm->isNew() title / url switch', 'the submit reads Create or Save by mode, where OpenPNE 3 left the form default Send on both'),
                new ScreenElement('name input', L::Two, S::Ported, 'CommunityForm name (opValidatorString max_length 64)'),
                new ScreenElement('category choice', L::Two, S::Ported, 'CommunityForm community_category_id sfWidgetFormChoice'),
                new ScreenElement('description textarea', L::Two, S::Ported, 'community_config.yml description (FormType textarea)'),
                new ScreenElement('register policy choice', L::Two, S::Ported, 'community_config.yml register_policy (FormType radio)', 'ul.radio_list of input.input_radio + label with OpenPNE 3\'s ids, as the radio widget drew it; the captions are JoinPolicy::label()\'s, not OpenPNE 3\'s'),
                new ScreenElement('topic read authority (public_flag)', L::Two, S::Ported, 'opCommunityTopicPlugin community_config.yml public_flag', 'radio pair with the OpenPNE 3 choice captions, shared with the community home display'),
                new ScreenElement('topic create authority (topic_authority)', L::Two, S::Ported, 'opCommunityTopicPlugin community_config.yml topic_authority', 'radio pair with the OpenPNE 3 choice captions, shared with the community home display'),
                new ScreenElement('join-notification mail choice', L::Two, S::Ported, 'CommunityConfigForm is_send_pc_joinCommunity_mail (Receive / Don\'t Receive + help line)', 'the two-option radio list with the help line below it'),
                new ScreenElement('photo upload + remove', L::Two, S::Ported, 'CommunityFileForm file (sfWidgetFormInputFileEditable, with_delete)', 'the current photo, input#community_file_file, then the #community_file_file_delete checkbox'),
                new ScreenElement('field order and ids', L::Three, S::Ported, 'CommunityForm (name, category) + CommunityConfigForm (public_flag, topic_authority, register_policy, description, join mail) + CommunityFileForm', 'rows in that order under the OpenPNE 3 ids (community_name, community_community_category_id, community_config_*), each th a label'),
                new ScreenElement('delete-community box', L::Two, S::Ported, "op_include_parts('buttonBox', 'deleteForm')", 'GET form to the delete confirm page, administrator only (a sub-admin may edit but not delete)'),
                new ScreenElement('required-field markers', L::Three, S::Partial, "_partsForm.php mark_required_field + '%0% is required field.'", 'starred where GroupRequest requires the field (name and the three choices); OpenPNE 3 also starred the description and the join mail, which OpenPNE 4 accepts empty or absent'),
            ],
            // joinInput.php / joinError.php → group/join.blade.php
            'join' => [
                new ScreenElement('join confirmation form', L::One, S::Ported, "op_include_form('communityJoining', \$form, body + title)", 'OpenPNE 4 words the question per register policy and adds a Cancel link'),
                new ScreenElement('optional note field (approval groups)', L::One, S::Ported, "opMessagePlugin's community_join[message] textarea", 'kept on the join request and shown to the admin in the approval queue; no message is sent to the inbox'),
                new ScreenElement('community preview rows (photo 76×76 + name link)', L::Two, S::Ported, 'joinInput.php firstRow slot'),
                new ScreenElement('already-joined error page', L::Three, S::Ported, 'joinError.php', 'group/error.blade.php: the error box + the history-back line; Modern still returns to the community'),
            ],
            // quitSuccess.php / quitError.php → group/quit.blade.php
            'quit' => [
                new ScreenElement('leave confirmation form', L::One, S::Ported, "op_include_form('communityQuiting', \$form, body + title)", 'OpenPNE 4 adds a Cancel link'),
                new ScreenElement('community preview rows (photo 76×76 + name link)', L::Two, S::Ported, 'quitSuccess.php firstRow slot'),
                new ScreenElement('administrator error page', L::Three, S::Ported, 'quitError.php', 'group/error.blade.php: the error box + the history-back line; Modern still returns to the community'),
            ],
            // deleteSuccess.php → group/delete.blade.php
            'delete' => [
                new ScreenElement('delete confirmation (yesNo)', L::One, S::Ported, "op_include_parts('yesNo', 'deleteConfirmForm')", 'OpenPNE 4 adds the .block statement OpenPNE 3 left to the box title'),
                new ScreenElement('negative answer as a second form', L::Three, S::Partial, '_partsYesNo.php no_form / no_url', 'a GET form home; OpenPNE 3 posted back to the delete URL, which redirected home'),
            ],
            // memberManageSuccess.php → group/manage.blade.php, plus the OpenPNE 4-native
            // approval queue that borrows this body id (group/pending.blade.php)
            'memberManage' => [
                new ScreenElement('hand-written parts box + div.item roster table', L::Two, S::Ported, 'memberManageSuccess.php <div class="parts"> … <div class="item"><table>', 'no kind and no id in OpenPNE 3; the id here is OpenPNE 4\'s own'),
                new ScreenElement('member link per row', L::Two, S::Ported, 'memberManageSuccess.php td.member op_link_to_member'),
                new ScreenElement('drop-member link', L::One, S::Ported, "td.drop link_to('community/dropMember')", 'plain-member rows only, so admin / sub-admin rows and the viewer are never droppable'),
                new ScreenElement('sub-administrator appoint / demote links', L::One, S::Partial, "td.sub_admin_request link_to('community/subAdminRequest' or 'community/removeSubAdmin')", "appointment takes effect on confirm, so OpenPNE 3's \"requesting … now\" holding state has no counterpart"),
                new ScreenElement('admin take-over link + pending status', L::One, S::Ported, "td.admin_request link_to('community/changeAdminRequest')"),
                new ScreenElement('pager navigation (above and below)', L::Two, S::Ported, 'memberManageSuccess.php pager slot rendered twice'),
                new ScreenElement('join-request approval queue', L::Two, S::Partial, 'community/_cautionAboutCommunityMemberPre.php → confirmation_list?category=community_confirm', 'an OpenPNE 4-native per-community queue (group.members.pending) borrowing this body id, with the manageList roster and approve / decline buttons; OpenPNE 3 approved joins from the global confirmation center, which is not ported. The note on each join request shows beside the applicant, as opMessagePlugin showed it in that center'),
                new ScreenElement('sub-admin / admin-transfer request notices', L::Two, S::Partial, '_cautionAboutSubAdminRequest.php + _cautionAboutChangeAdminRequest.php p.caution', 'the nominee decides from a banner on the community home plus a feed notification, the banner carrying the admin\'s note as opMessagePlugin put it in the confirmation center; there is no confirmation center to link to'),
            ],
            // subAdminRequestInput.php → group/member-action.blade.php (form kind)
            'subAdminRequest' => [
                new ScreenElement('appointment request form', L::One, S::Ported, "op_include_form('communitySubAdminRequest', \$form, title)", 'OpenPNE 4 adds the question paragraph OpenPNE 3 left to the title, plus a Cancel link'),
                new ScreenElement('nominee preview rows (photo 76×76 + nickname link)', L::Two, S::Ported, 'subAdminRequestInput.php firstRow slot', 'the confirm form opens with the photo and %nickname% rows, both linking to the profile'),
            ],
            // removeSubAdminInput.php → group/member-action.blade.php (yesNo kind)
            'removeSubAdmin' => [
                new ScreenElement('demote confirmation (yesNo)', L::One, S::Ported, "op_include_parts('yesNo', 'removeSubAdminConfirmForm', body)"),
                new ScreenElement('negative answer as a second form', L::Three, S::Ported, '_partsYesNo.php no_url=@community_memberManage, no_method=get', 'a GET form whose submit returns where no_url pointed'),
            ],
            // dropMemberInput.php → group/member-action.blade.php (yesNo kind)
            'dropMember' => [
                new ScreenElement('drop confirmation (yesNo)', L::One, S::Ported, "op_include_parts('yesNo', 'dropMemberConfirmForm', body)"),
                new ScreenElement('negative answer as a second form', L::Three, S::Ported, '_partsYesNo.php no_url=@community_memberManage, no_method=get', 'a GET form whose submit returns where no_url pointed'),
            ],
            // changeAdminRequestInput.php → group/member-action.blade.php (form kind)
            'changeAdminRequest' => [
                new ScreenElement('take-over request form', L::One, S::Ported, "op_include_form('communityAdminRequest', \$form, title)", 'OpenPNE 4 adds the question paragraph OpenPNE 3 left to the title, plus a Cancel link'),
                new ScreenElement('optional note field', L::One, S::Ported, "opMessagePlugin's admin_request[message] textarea", "kept on the pending transfer and shown on the nominee's banner on the community home; no message is sent to the inbox"),
                new ScreenElement('nominee preview rows (photo 76×76 + nickname link)', L::Two, S::Ported, 'changeAdminRequestInput.php firstRow slot', 'the confirm form opens with the photo and %nickname% rows, both linking to the profile'),
            ],
        ];
    }
}
