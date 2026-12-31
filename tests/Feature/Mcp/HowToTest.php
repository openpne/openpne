<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Auth\RegistrationMode;
use App\Mcp\HowTo\HowToTopic;
use App\Mcp\HowTo\Step;
use App\Mcp\McpAbilities;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use App\Support\SurfaceMode;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Support\AiReach;
use Tests\Feature\Mcp\Support\WithoutAi;

/**
 * What read-how-to tells holds only while the screens are as it says. Here every page it sends a member to is opened under each
 * setting it asks about, and each word it quotes is looked for in the source of that page, so that a screen reworded, moved or
 * switched off fails until the guide follows. tests/e2e/how-to.spec.ts goes through the same steps in a browser.
 */
class HowToTest extends McpTestCase
{
    private const SETTINGS = [
        'all on' => [],
        'mail off' => ['mail' => false],
        'friends off' => [Feature::Friend],
        'blocks off' => [Feature::Block],
        'diaries off' => [Feature::Diary],
        'groups off' => [Feature::Group],
        'talk off' => [Feature::GroupTalk],
        'only administrators invite' => ['registration' => RegistrationMode::AdminOnly],
        'closed' => ['registration' => RegistrationMode::Closed],
        'login IDs' => ['loginId' => true],
        'full' => ['full' => true],
        'no other service' => ['services' => []],
    ];

    /** What cannot be done under a setting, and nothing else. */
    private const IMPOSSIBLE = [
        'mail off' => [HowToTopic::EmailChange],
        'friends off' => [HowToTopic::FriendRequest],
        'blocks off' => [HowToTopic::Block],
        'diaries off' => [HowToTopic::DiaryAudience, HowToTopic::DiaryPicture, HowToTopic::DiaryDelete],
        'groups off' => [HowToTopic::GroupCreate],
        'only administrators invite' => [HowToTopic::Invite],
        'closed' => [HowToTopic::Invite],
        'full' => [HowToTopic::Invite],
        'no other service' => [HowToTopic::ExternalAccounts],
    ];

    /** Where a member needs a code against a forgotten password; elsewhere a mail brings them a new one. */
    private const PREPARES = ['mail off', 'login IDs'];

    /** Routes without a tool (AiReach) that no topic explains yet. A new one is to be put in a topic or here. */
    private const NOT_EXPLAINED = [
        // Signing in, and what an administrator or the page itself leads through.
        'login*', 'logout', 'two-factor.*', 'passkey.*', 'register*', 'invite_link.*', 'passport.*', 'mcp.*',
        'member.reauth.*', 'member.second-factor.*', 'member.admin_entry*',
        'member.config.ai*', 'member.config.connections.*', 'member.config.devices.*',
        'member.config.passkeys.*', 'member.config.recovery-codes.*',
        // The instructions of the server say who deletes a post and where; a diary has a topic, as members ask to hide it instead.
        'diary.comment.delete', 'timeline.delete', 'group.delete', 'group.topics.delete', 'group.topics.comment.delete',
        'group.events.delete', 'group.events.comment.delete', 'group.talk.delete', 'message.*', 'polls.*',
        'friend.unlink.submit', 'friend.link', 'friend.accept', 'friend.cancel', 'friend.reject', 'friend.requests', 'notifications.center.friend*',
        // Running a group once it is made.
        'group.todo.lists.*', 'group.todo.order', 'group.todo.own.order',
        'group.cover.*', 'group.join', 'group.join.cancel', 'group.quit', 'group.stickers.*', 'group.members.*', 'group.talk.notify',
        'member.avatar.*', 'member.cover.*', 'member.config*', 'compose.editor', 'locale.switch', 'push.subscriptions.*', 'linkCard.visibility',
        'home.look_back.*', 'upload_file.*',
    ];

    /** The routes a topic stands for besides those it opens. */
    private const EXPLAINED = [
        'password.*', 'password_help*', 'member.config.mfa.*', 'member.config.password*', 'member.config.email*', 'member.config.withdrawal*', 'member.config.notifications*',
        'block.*', 'member.invite*', 'member.profile.*', 'diary.delete', 'group.save',
    ];

    /** Classic pages that come only as the answer to a press, with the words of the steps after it. */
    private const ANSWERED_WITH = ['two-factor' => 'views/member/mfa-setup.blade.php'];

    /** @return iterable<string, array{string, SurfaceMode}> */
    public static function sites(): iterable
    {
        foreach (array_keys(self::SETTINGS) as $name) {
            foreach ([SurfaceMode::ModernOnly, SurfaceMode::ClassicOnly] as $mode) {
                yield "{$name}, {$mode->value}" => [$name, $mode];
            }
        }
    }

    #[DataProvider('sites')]
    public function test_each_step_is_on_the_page_as_the_site_is_set(string $setting, SurfaceMode $mode): void
    {
        $this->site(self::SETTINGS[$setting], $mode);
        $look = $mode->defaultSurface();
        Member::factory()->create(['id' => 1]); // The first member of a site cannot withdraw.
        $member = Member::factory()->create();
        // Whom no mail reaches, for what is theirs alone.
        $unmailed = Member::factory()->create(['email' => null, 'login_id' => 'kim']);
        if (! in_array($setting, self::PREPARES, true)) {
            $unmailed->delete();
        }
        $ids = [
            'diary.show' => Diary::factory()->create(['member_id' => $member->getKey()])->getKey(),
            'friend.link.show' => Member::factory()->create()->getKey(),
        ];
        $ids['diary.edit'] = $ids['diary.show'];
        $wrong = [];

        foreach (HowToTopic::cases() as $topic) {
            $guide = $topic->guide();
            $impossible = $topic === HowToTopic::OwnPostsDownload || in_array($topic, self::IMPOSSIBLE[$setting] ?? [], true)
                || ($topic === HowToTopic::PasswordPrepare && ! in_array($setting, self::PREPARES, true));
            $this->assertSame($impossible, $guide->cannot !== null, $topic->value);
            $this->assertSame($impossible, $guide->steps === [], $topic->value);

            $visit = function (string $url) use ($guide, $topic, $member, $unmailed): TestResponse {
                if ($guide->signedOut && ! str_contains($url, '/member/')) {
                    $this->app['auth']->guard()->logout();
                } else {
                    $this->actingAs($topic === HowToTopic::PasswordPrepare ? $unmailed : $member);
                }

                return $this->get($url);
            };
            $page = null;
            $drawn = false;
            foreach (array_filter($guide->steps, fn (Step $step): bool => $step->isOn($look)) as $step) {
                if ($step->route !== null) {
                    $url = str_replace('{id}', (string) ($ids[$step->route] ?? ''), (string) $step->url());
                    $page = $visit($url);
                    // Until something is pressed the member is on the page just opened.
                    $drawn = $look === Surface::Classic;
                    if ($page->status() !== 200) {
                        $wrong[] = "{$topic->value}: {$url} answers {$page->status()}";
                    }

                    continue;
                }
                foreach ($step->words() as $word) {
                    $shown = $word === $step->word ? (string) $step->shown() : __($word);
                    $answer = ! $drawn && $look === Surface::Classic ? self::ANSWERED_WITH[$topic->value] ?? null : null;
                    if (! ($drawn ? self::isDrawnOn($page, $shown) : $this->isOn($page, $word, $answer))) {
                        $wrong[] = "{$topic->value}: “{$word}” is not on {$url}";
                    }
                }
                $drawn = $drawn && $step->does !== 'Press';
            }
            preg_match_all('/http[^\s,;]*[^\s,;.)]/', implode(' ', $guide->facts), $told);
            foreach ($told[0] as $url) {
                if ($visit($url)->status() !== 200) {
                    $wrong[] = "{$topic->value}: a fact names {$url}, which is not there";
                }
            }
            foreach ($guide->screenSays as $said) {
                if (! $this->isOn($page, $said)) {
                    $wrong[] = "{$topic->value}: the screen no longer says “{$said}”";
                }
            }
        }

        $this->assertSame([], $wrong, 'read-how-to would send a member to these and they would not find them. Follow the screen in app/Mcp/HowTo/HowToTopic.php.');
    }

    public function test_what_it_says_cannot_be_done_is_refused_by_the_site(): void
    {
        $member = Member::factory()->create();
        $other = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);

        foreach ([
            'friends off' => [route('friend.link.show', ['id' => $other->getKey()])],
            'diaries off' => [route('diary.edit', $diary), route('diary.show', $diary)],
            'groups off' => [route('group.edit')],
            'only administrators invite' => [route('member.invite')],
            'closed' => [route('member.invite')],
        ] as $setting => $urls) {
            $this->site(self::SETTINGS[$setting], SurfaceMode::ModernOnly);
            foreach ($urls as $url) {
                $this->assertSame(404, $this->actingAs($member)->get($url)->status(), "{$setting}: {$url}");
            }
        }
        $this->site(self::SETTINGS['blocks off'], SurfaceMode::ClassicOnly);
        $this->assertStringNotContainsString('name="member_id"', (string) $this->actingAs($member)->get(route('block.list'))->assertOk()->getContent());
    }

    public function test_every_route_without_a_tool_is_in_a_topic_or_named_as_left_out(): void
    {
        $opened = [];
        $this->site([], SurfaceMode::ModernDefault);
        foreach (HowToTopic::cases() as $topic) {
            array_push($opened, ...array_filter(array_map(fn (Step $step): ?string => $step->route, $topic->guide()->steps)));
        }
        $decided = [...self::NOT_EXPLAINED, ...self::EXPLAINED, ...$opened];
        $undecided = [];
        foreach (AiReach::WITHOUT as [$why, $patterns]) {
            if ($why !== WithoutAi::PartOfAnother) {
                array_push($undecided, ...array_filter($patterns, fn (string $pattern): bool => ! in_array($pattern, $decided, true) && ! array_any($decided, fn (string $one): bool => str_ends_with($one, '*') && str_starts_with($pattern, substr($one, 0, -1)))));
            }
        }

        $this->assertSame([], $undecided, 'A member does this on a screen alone, and nobody has said whether read-how-to explains it. Add a topic to HowToTopic, or the route to NOT_EXPLAINED here.');
    }

    public function test_the_list_names_every_topic_and_the_answer_is_in_the_language_asked_for(): void
    {
        $this->site([], SurfaceMode::ClassicDefault);
        $token = $this->token(Member::factory()->create(['locale' => 'ja']), [McpAbilities::READ, McpAbilities::MEMBER]);

        $list = $this->read($token, []);
        $this->assertSame(array_column(HowToTopic::cases(), 'value'), array_column($list['topics'], 'topic'));
        $this->assertSame([[]], array_unique(array_column($list['topics'], 'steps'), SORT_REGULAR));

        $japanese = $this->read($token, ['topic' => 'withdraw']);
        $this->assertSame('ja', $japanese['language']);
        $this->assertSame([__('Classic', locale: 'ja'), __('Modern', locale: 'ja')], array_column($japanese['topics'][0]['steps'], 'look'));
        $this->assertStringContainsString(__('Proceed to withdrawal', locale: 'ja'), json_encode($japanese, JSON_UNESCAPED_UNICODE));

        $english = json_encode($this->read($token, ['topic' => 'withdraw', 'language' => 'en']), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Proceed to withdrawal', $english);
        $this->assertDoesNotMatchRegularExpression('/\p{Hiragana}|%\w+%/u', $english);
    }

    /** @param  array<int|string, mixed>  $setting */
    private function site(array $setting, SurfaceMode $mode): void
    {
        foreach ([Feature::Friend, Feature::Block, Feature::Diary, Feature::Group, Feature::GroupTalk] as $feature) {
            $this->setSnsSetting($feature->settingKey(), ! in_array($feature, $setting, true));
        }
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, ($setting['registration'] ?? RegistrationMode::Invite)->value);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $mode->value);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, $setting['loginId'] ?? false);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, ($setting['full'] ?? false) ? 1 : null);
        config([
            'openpne.mail_enabled' => $setting['mail'] ?? true,
            'openpne.sign_in_providers' => $setting['services'] ?? ['google' => ['client_id' => 'id', 'client_secret' => 'secret']],
        ]);
    }

    /** Whether the page as sent has the word, which on Classic is what the member sees. */
    private static function isDrawnOn(TestResponse $page, string $shown): bool
    {
        $html = html_entity_decode((string) $page->getContent(), ENT_QUOTES);
        $said = preg_quote($shown, '/');

        return preg_match("/(>|value=\"|aria-label=\"|alt=\")\s*{$said}\s*(<|\")/u", $html) === 1;
    }

    /** Whether the page has the word: written in its source or, for a choice the server names, among what the page was given. */
    private function isOn(?TestResponse $page, string $word, ?string $answer = null): bool
    {
        $this->assertNotNull($page, 'The first step is to open a page.');
        $view = $page->baseResponse->original;
        $this->assertInstanceOf(View::class, $view);
        $modern = $view->getData()['page'] ?? null;
        if ($modern !== null) {
            $given = array_diff_key($modern['props'], ['translations' => true]);
            $sources = self::sources(resource_path("js/pages/{$modern['component']}.tsx"));
        } else {
            $given = [];
            $sources = self::sources($answer === null ? $view->getPath() : resource_path($answer));
        }
        $quoted = '/([\'"`])'.str_replace("'", "\\\\?'", preg_quote($word, '/')).'\1/';

        return array_any($sources, fn (string $source): bool => preg_match($quoted, $source) === 1)
            || in_array($word, self::strings($given), true)
            || ($modern === null && str_contains(html_entity_decode((string) $page->getContent(), ENT_QUOTES), '>'.__($word).'<'));
    }

    /** @return list<string> */
    private static function strings(mixed $given): array
    {
        $strings = [];
        $given = json_decode((string) json_encode($given), true);
        array_walk_recursive($given, function (mixed $value) use (&$strings): void {
            is_string($value) && $strings[] = $value;
        });

        return $strings;
    }

    /** @return array<string, string> the file and those of its own folders it takes in, by path */
    private static function sources(string $path, array &$read = []): array
    {
        if (isset($read[$path]) || ! is_file($path)) {
            return $read;
        }
        $read[$path] = $source = (string) file_get_contents($path);
        if (str_ends_with($path, '.blade.php')) {
            preg_match_all('/@include(?:If|When|Unless)?\([^\'"]*[\'"]([\w.-]+)[\'"]/', $source, $included);
            preg_match_all('/<x-([\w.-]+)/', $source, $components);
            foreach ([...$included[1], ...array_map(fn (string $name): string => "components.{$name}", $components[1])] as $name) {
                self::sources(resource_path('views/'.str_replace('.', '/', $name).'.blade.php'), $read);
            }

            return $read;
        }
        // Not the frame around every page, whose words are not what a page is opened for.
        preg_match_all('/from [\'"](@\/|\.{1,2}\/)([^\'"]+)[\'"]/', $source, $imports, PREG_SET_ORDER);
        foreach ($imports as [, $from, $name]) {
            if (str_contains($name, 'layouts/')) {
                continue;
            }
            $base = $from === '@/' ? resource_path("js/{$name}") : dirname($path)."/{$from}{$name}";
            foreach (['.tsx', '.ts', '/index.tsx', '/index.ts'] as $end) {
                if (($file = realpath($base.$end)) !== false) {
                    self::sources($file, $read);
                }
            }
        }

        return $read;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(string $token, array $arguments): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read-how-to', 'arguments' => (object) $arguments],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');
    }
}
