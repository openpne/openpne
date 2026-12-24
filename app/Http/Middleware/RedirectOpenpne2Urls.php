<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * OpenPNE 2 served every page at the root (`/?m=pc&a=page_fh_diary&target_c_diary_id=5`), and OpenPNE 3
 * sent those addresses on, so the bodies of a site that moved twice still link through them.
 */
class RedirectOpenpne2Urls
{
    /**
     * OpenPNE 3's own map (apps/pc_frontend/config/op2urls.php), without the pages OpenPNE 4 lacks.
     * A page whose address holds `{id}` needs its parameter; for the rest it is optional.
     *
     * @var array<string, array{0: string, 1: ?string}>
     */
    public const PAGES = [
        'page_f_home' => ['/member/{id}', 'target_c_member_id'],
        'page_h_search_result' => ['/member/search', null],
        'page_h_config' => ['/member/config', null],
        'page_h_invite' => ['/invite', null],
        'page_fh_friend_list' => ['/friend/list', 'target_c_member_id'],
        'page_h_manage_friend' => ['/friend/manage', null],
        'page_fh_diary' => ['/diary/{id}', 'target_c_diary_id'],
        'page_fh_diary_list' => ['/diary/listMember/{id}', 'target_c_member_id'],
        'page_h_diary_list_all' => ['/diary/list', null],
        'page_h_diary_list_friend' => ['/diary/listFriend', null],
        'page_fh_comment_list' => ['/diary/comment/history', null],
        'page_c_home' => ['/community/{id}', 'target_c_commu_id'],
        'page_c_join_request' => ['/community/join?id={id}', 'target_c_commu_id'],
        'page_c_join_commu' => ['/community/join?id={id}', 'target_c_commu_id'],
        'page_c_member_list' => ['/community/member/list?id={id}', 'target_c_commu_id'],
        'page_c_edit_member' => ['/community/member/manage/{id}', 'target_c_commu_id'],
        'page_fh_com_list' => ['/community/joinList', 'target_c_member_id'],
        'page_h_com_find_all' => ['/community/search', null],
        'page_h_com_add' => ['/community/edit', null],
        'page_c_topic_list' => ['/communityTopic/listCommunity/{id}', 'target_c_commu_id'],
        'page_c_topic_detail' => ['/communityTopic/{id}', 'target_c_commu_topic_id'],
        'page_c_com_topic_find' => ['/communityTopic/search/{id}', 'c_commu_id'],
        'page_h_com_topic_find_all' => ['/communityTopic/search', null],
        'page_h_com_comment_list' => ['/communityTopic/recentlyTopicList', null],
        'page_c_event_list' => ['/communityEvent/listCommunity/{id}', 'target_c_commu_id'],
        'page_c_event_detail' => ['/communityEvent/{id}', 'target_c_commu_topic_id'],
        'page_c_event_member_list' => ['/communityEvent/{id}/memberList', 'target_c_commu_topic_id'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $page = $request->query('a');
        $target = is_string($page) ? $this->target($page, $request) : null;

        return $target === null ? $next($request) : redirect($target);
    }

    private function target(string $page, Request $request): ?string
    {
        if (! isset(self::PAGES[$page])) {
            return null;
        }
        [$path, $parameter] = self::PAGES[$page];
        $id = $parameter === null ? null : $request->query($parameter);
        $id = is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1 ? $id : null;

        if (str_contains($path, '{id}')) {
            return $id === null ? null : str_replace('{id}', $id, $path);
        }

        return $id === null ? $path : $path.'?id='.$id;
    }
}
