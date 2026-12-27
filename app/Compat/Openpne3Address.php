<?php

declare(strict_types=1);

namespace App\Compat;

use Illuminate\Http\Request;

/**
 * An OpenPNE 3 address that no route here answers, in one of the two other spellings OpenPNE 3 took:
 * behind a front controller (`/mobile_frontend.php/diary/5`), or as symfony 1's default route
 * (`/community/home/id/3`, with `/key/value` pairs in the path). `Route::fallback()` asks it, so a
 * page that exists is never affected.
 */
final class Openpne3Address
{
    private const FRONT_CONTROLLER = '/\A(?:pc|mobile)_frontend(?:_dev)?\.php\z/';

    /**
     * `module/action` to the page that answers it. `{id}` takes the `id` parameter, which has to be
     * a number then; `=` keeps no parameter, for a link whose mailed token is not honoured. Modules that
     * switched the default route off (default, diary, communityTopic, communityEvent) have no such addresses.
     *
     * @var array<string, list<string>> the first target whose parameter is there wins
     */
    public const PAGES = [
        'member/home' => ['=/'],
        'member/index' => ['=/'],
        'member/profile' => ['/member/{id}'],
        'member/editProfile' => ['=/member/edit/profile'],
        'member/configImage' => ['=/member/image/config'],
        'member/config' => ['/member/config'],
        'member/invite' => ['=/invite'],
        'member/search' => ['/member/search'],
        'member/delete' => ['=/leave'],
        'member/registerInput' => ['=/member/register'],
        'member/configComplete' => ['=/member/config/email'],
        'friend/list' => ['/friend/list'],
        'friend/manage' => ['/friend/manage'],
        'friend/link' => ['/friend/link'],
        'friend/unlink' => ['/friend/unlink/{id}'],
        'friend/showImage' => ['/friend/showImage/{id}'],
        'community/home' => ['/community/{id}'],
        'community/search' => ['/community/search'],
        'community/joinlist' => ['/community/joinList'],
        'community/joinList' => ['/community/joinList'],
        'community/edit' => ['/community/edit'],
        'community/delete' => ['/community/delete/{id}'],
        'community/join' => ['/community/join'],
        'community/quit' => ['/community/quit'],
        'community/memberList' => ['/community/member/list'],
        'community/memberManage' => ['/community/member/manage/{id}'],
        'community/dropMember' => ['/community/member/drop'],
        'community/subAdminRequest' => ['/community/member/appointSubAdmin'],
        'community/removeSubAdmin' => ['/community/member/demoteSubAdmin'],
        'community/changeAdminRequest' => ['/community/member/transferAdmin'],
        'confirmation/list' => ['/confirmation'],
        'message/sendToFriend' => ['/message/sendToFriend'],
        'message/smtChain' => ['/message/smtChain'],
        'message/reply' => ['/message/reply/{id}'],
        'message/edit' => ['/message/edit/{id}'],
        'timeline/member' => ['/member/{id}/timeline', '=/member/showActivity'],
        'timeline/community' => ['/community/{id}/timeline'],
        'timeline/show' => ['/timeline/show/id/{id}'],
        'timeline/sns' => ['=/timeline'],
        'opAuthMailAddress/requestRegisterURL' => ['=/register'],
        'opAuthMailAddress/register' => ['=/member/register'],
        'opAuthMailAddress/helpLoginError' => ['=/forgot-password'],
        'opAuthMailAddress/passwordRecovery' => ['=/forgot-password'],
        'opAuthMailAddress/passwordRecoveryComplete' => ['=/forgot-password'],
    ];

    /** The address to send this request on to, or null when it is no such spelling. */
    public static function target(Request $request): ?string
    {
        if (! $request->isMethodSafe()) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $request->decodedPath()), fn (string $segment): bool => $segment !== ''));

        // `..` would climb out of a site installed in a subdirectory.
        if (array_intersect($segments, ['.', '..']) !== []) {
            return null;
        }

        if ($segments !== [] && preg_match(self::FRONT_CONTROLLER, $segments[0]) === 1) {
            // Encoded again and without its empty segments, so what follows the script can only name a path here.
            return self::address('/'.implode('/', array_map(rawurlencode(...), array_slice($segments, 1))), $request->query());
        }

        return self::page($segments, $request->query());
    }

    /**
     * @param  list<string>  $segments
     * @param  array<array-key, mixed>  $query
     */
    private static function page(array $segments, array $query): ?string
    {
        // OpenPNE 3 wrote pairs only: a name with no value is a page of this site that is not there.
        if (count($segments) < 2 || count($segments) % 2 !== 0) {
            return null;
        }

        // A pair in the path outranks the query, as in symfony 1.
        $parameters = $query;
        foreach (array_chunk(array_slice($segments, 2), 2) as [$name, $value]) {
            $parameters[$name] = $value;
        }
        $id = $parameters['id'] ?? null;
        $id = is_string($id) && preg_match('/\A[0-9]{1,20}\z/', $id) === 1 ? $id : null;

        foreach (self::PAGES[$segments[0].'/'.$segments[1]] ?? [] as $page) {
            if (str_starts_with($page, '=')) {
                return substr($page, 1);
            }
            if (! str_contains($page, '{id}')) {
                return self::address($page, $parameters);
            }
            if ($id !== null) {
                return self::address(str_replace('{id}', $id, $page), array_diff_key($parameters, ['id' => null]));
            }
        }

        return null;
    }

    /** @param  array<array-key, mixed>  $parameters */
    private static function address(string $path, array $parameters): string
    {
        return $parameters === [] ? $path : $path.'?'.http_build_query($parameters);
    }
}
