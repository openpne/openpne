<?php

/**
 * OpenPNE 3 `module/action` → route name (or a literal URL for an action OpenPNE 3 never named),
 * split `no_id` / `with_id` because symfony resolved one pair to different routes by context. A pair absent here, or whose module disabled OpenPNE 3's
 * global `/:module/:action` fallback, is left unresolved by the upgrade.
 */

return [
    'member/index' => ['no_id' => 'member_index'],
    'member/profile' => ['no_id' => 'member_profile_mine', 'with_id' => 'member_profile'],
    'member/search' => ['no_id' => 'member_search'],
    'member/editProfile' => ['no_id' => 'member_editProfile'],
    'member/config' => ['no_id' => 'member_config'],
    'member/invite' => ['no_id' => 'member_invite'],
    'member/logout' => ['no_id' => 'member_logout'],
    'member/home' => ['no_id' => 'homepage'],
    'member/configImage' => ['no_id' => 'member_config_image'],
    'member/delete' => ['no_id' => 'member_delete'],

    'member/showActivity' => ['no_id' => '/member/showActivity', 'with_id' => '/member/showActivity?id=:id'],
    'member/showAllMemberActivity' => ['no_id' => '/member/showAllMemberActivity'],

    'friend/list' => ['no_id' => 'friend_list'],
    'friend/manage' => ['no_id' => 'friend_manage'],
    'friend/link' => ['with_id' => '/friend/link?id=:id'],
    'friend/unlink' => ['with_id' => 'obj_friend_unlink'],
    'friend/showActivity' => ['no_id' => '/friend/showActivity'],

    'diary/index' => ['no_id' => 'diary_index'],
    'diary/list' => ['no_id' => 'diary_list'],
    'diary/listMember' => ['no_id' => 'diary_list_mine', 'with_id' => 'diary_list_member'],
    'diary/listFriend' => ['no_id' => 'diary_list_friend'],
    'diary/search' => ['no_id' => 'diary_search'],
    'diary/new' => ['no_id' => 'diary_new'],
    'diary/show' => ['with_id' => 'diary_show'],
    'diaryComment/history' => ['no_id' => 'diary_comment_history'],

    'community/joinList' => ['no_id' => 'community_joinlist'],
    'community/joinlist' => ['no_id' => 'community_joinlist'],
    'community/search' => ['no_id' => 'community_search'],
    'community/home' => ['with_id' => 'community_home'],
    'community/join' => ['no_id' => 'community_join'],
    'community/quit' => ['no_id' => 'community_quit'],
    'community/edit' => ['no_id' => 'community_edit', 'with_id' => '/groups/edit?id=:id'],
    'community/delete' => ['with_id' => 'community_delete'],
    'community/memberList' => ['with_id' => 'community_memberList'],
    'community/memberManage' => ['with_id' => 'community_memberManage'],

    'communityTopic/listCommunity' => ['with_id' => 'communityTopic_list_community'],
    'communityTopic/search' => ['no_id' => 'communityTopic_search_all', 'with_id' => 'communityTopic_search'],
    'communityTopic/show' => ['with_id' => 'communityTopic_show'],
    'communityTopic/new' => ['with_id' => 'communityTopic_new'],
    'communityTopic/searchForm' => ['no_id' => 'communityTopic_search_form'],
    'communityTopic/recentlyTopicList' => ['no_id' => 'communityTopic_recently_topic_list'],
    'communityEvent/listCommunity' => ['with_id' => 'communityEvent_list_community'],
    'communityEvent/show' => ['with_id' => 'communityEvent_show'],
    'communityEvent/new' => ['with_id' => 'communityEvent_new'],
    'communityEvent/recentlyEventList' => ['no_id' => 'communityEvent_recently_event_list'],

    'message/index' => ['no_id' => 'receiveList'],
    'message/receiveList' => ['no_id' => 'receiveList'],
    'message/sendList' => ['no_id' => 'sendList'],
    'message/draftList' => ['no_id' => 'draftList'],
    'message/dustList' => ['no_id' => 'dustList'],
    'message/sendToFriend' => ['with_id' => '/message/sendToFriend?id=:id'],

    'timeline/sns' => ['no_id' => '/timeline'],
    'timeline/member' => ['no_id' => '/member/showActivity', 'with_id' => 'member_timeline'],
    'timeline/community' => ['with_id' => 'community_timeline'],

    'confirmation/list' => ['no_id' => '/confirmation'],
];
