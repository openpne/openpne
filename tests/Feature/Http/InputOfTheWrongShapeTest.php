<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\AdminRealm;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every member route is sent a list, and then a NUL byte, under every input name the app reads: the
 * answer may refuse it but not fail. A form in a browser sends neither, so no other test does.
 */
class InputOfTheWrongShapeTest extends TestCase
{
    use RefreshDatabase;

    /** @param  string|list<string>  $value */
    #[DataProvider('values')]
    public function test_no_route_fails_on_it(string|array $value, bool $signedIn): void
    {
        $this->withoutVite();
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernDefault);
        $names = self::inputNames();
        foreach (['open_date', 'purpose', 'box', 'body', 'poll', 'area', 'due', 'until', 'emoji'] as $sentinel) {
            $this->assertContains($sentinel, $names);
        }
        $input = array_fill_keys($names, $value);
        $member = Member::factory()->create();
        $records = $this->recordsOf($member);

        $failures = [];
        $swept = 0;
        foreach (Route::getRoutes() as $route) {
            if ($this->isOutsideTheSweep($route)) {
                continue;
            }
            $swept++;
            $method = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']))[0];
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            // A limiter reads its key from the input too, so none is taken away; its count starts again instead.
            Cache::flush();
            if ($signedIn) {
                $this->actingAs($member, 'member');
                // Marks the session as signed in, without which the identity checks answer before they read the input.
                $this->grantFor($member, ReauthPurpose::PasswordChange);
            }
            // One route's write must not take the records from the next.
            DB::beginTransaction();
            $response = $this->call($method, $this->urlOf($route, $records), $input);
            DB::rollBack();
            if ($response->isServerError()) {
                $failures[] = sprintf('%s /%s: %s', $method, $route->uri(), $response->exception?->getMessage());
            }
        }

        $this->assertSame([], $failures);
        $this->assertGreaterThan(250, $swept);
    }

    /** @return array<string, array{string|list<string>, bool}> */
    public static function values(): array
    {
        return [
            'a list from a member' => [['x'], true],
            'a list from a guest' => [['x'], false],
            'a NUL byte from a member' => ["a\0b", true],
            'a NUL byte from a guest' => ["a\0b", false],
        ];
    }

    /** @return list<string> the names handed to a request's readers and those a FormRequest, or what it takes them from in the feature, has rules for. */
    private static function inputNames(): array
    {
        $names = [];
        foreach (Finder::create()->files()->name('*.php')->in([app_path('Http'), app_path('Features')]) as $file) {
            $code = $file->getContents();
            preg_match_all("/(?:input|query|string|integer|boolean|has|filled|date|enum|only|validated)\\('(\\w+)/", $code, $read);
            preg_match_all("/^(?: {12}| {8}return \\[)'(\\w+)(?:\\.[\\w.*]+)?' => /m", preg_match('/(Request|Input)\.php$/', $file->getFilename()) === 1 ? $code : '', $ruled);
            $names = [...$names, ...$read[1], ...$ruled[1]];
        }

        return array_values(array_unique($names));
    }

    private function isOutsideTheSweep(RoutingRoute $route): bool
    {
        $path = preg_replace('/\{[^}]+\}/', 'x', $route->uri());

        return $route->isFallback
            || in_array(explode('/', $route->uri())[0], ['mcp', 'storage'], true)
            || AdminRealm::matches(Request::create('/'.ltrim($path, '/')));
    }

    /** @return array<string, int|string> a record of the member's for each route parameter that names one. */
    private function recordsOf(Member $member): array
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->admin()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        $in = ['group_id' => $group->id, 'member_id' => $member->id];

        return [
            'purpose' => ReauthPurpose::PasswordChange->value,
            'member' => $member->id,
            'group' => $group->id,
            'topic' => GroupTopic::factory()->create($in)->id,
            'event' => GroupEvent::factory()->create($in)->id,
            'message' => GroupMessage::factory()->create($in)->id,
            'diary' => Diary::factory()->create(['member_id' => $member->id])->id,
            'timelinePost' => TimelinePost::factory()->create(['member_id' => $member->id])->id,
        ];
    }

    /** @param  array<string, int|string>  $records */
    private function urlOf(RoutingRoute $route, array $records): string
    {
        return '/'.preg_replace_callback(
            '/\{(\w+)(?::\w+)?\??\}/',
            static fn (array $match): string => (string) ($records[$match[1]] ?? '1'),
            $route->uri(),
        );
    }
}
