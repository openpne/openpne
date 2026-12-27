<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\DirectMessage\Serializers\ConversationMessageSerializer;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Features\Notifications\NotificationTargetType;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\McpTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Feature\Mcp\Support\AiReach;
use Tests\Feature\Mcp\Support\WithoutAi;

/**
 * A route, a form's field, a part of a post or a place a notification leads to that comes new fails here until somebody has
 * decided what an AI client does with it.
 * The admin panel is not looked at: an AI reaches it by proposals alone, and ProposableSetting asks the same of a new setting.
 *
 * What it does not see: what a controller reads or checks by itself, such as a filter of a list; of what Modern shows, the props
 * beside the post, what is inside a key, a row of a list, and a key given only at times; and whether a tool is any good to use.
 */
class AiReachTest extends McpTestCase
{
    private const HOW = ' Decide by docs/internals/mcp.md, "When a feature is added", and write it in tests/Feature/Mcp/Support/AiReach.php. '
        .'For something a site added to its own source, a line in %s is enough.';

    public function test_every_route_says_what_an_ai_client_does_there(): void
    {
        $undecided = array_filter(
            array_keys($this->routes()),
            fn (string $name): bool => ! isset(AiReach::TOOLS[$name]) && ! isset(AiReach::MISSING[$name]) && $this->without($name) === null,
        );

        $this->assertSame([], array_values($undecided), 'Nobody has said whether an AI client can do what these routes do.'.sprintf(self::HOW, 'MISSING'));
    }

    public function test_a_route_without_a_name_is_none_a_member_uses(): void
    {
        $unnamed = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => blank($route->getName()) && ! $route->isFallback && ! self::ofThePanel($route) && ! self::redirects($route))
            ->map(fn (RoutingRoute $route): string => $route->uri())
            ->reject(fn (string $uri): bool => Str::is(AiReach::UNNAMED, $uri))
            ->unique()->values()->all();

        $this->assertSame([], $unnamed, 'Give these routes a name, so that AiReach can say what an AI client does there; put one that a package brings in AiReach::UNNAMED.');
    }

    public function test_what_is_said_of_a_route_is_true(): void
    {
        $routes = $this->routes();
        $tools = $this->tools();
        $wrong = [];

        foreach (AiReach::TOOLS as $name => $named) {
            if (! isset($routes[$name])) {
                $wrong[$name] = 'no such route';

                continue;
            }
            foreach ($named as $tool) {
                if (! isset($tools[$tool])) {
                    $wrong[$name] = "no such tool as {$tool}";
                } elseif ($tools[$tool]->writes() !== ! in_array('GET', $routes[$name]->methods(), true)) {
                    $wrong[$name] = "one of the route and {$tool} writes and the other reads";
                }
            }
        }
        foreach (AiReach::MISSING as $name => $what) {
            $wrong[$name] = match (true) {
                ! isset($routes[$name]) => 'no such route',
                isset(AiReach::TOOLS[$name]) => 'there is a tool, so take the line out of MISSING',
                default => $wrong[$name] ?? null,
            };
        }
        foreach (AiReach::WITHOUT as [, $patterns]) {
            foreach ($patterns as $pattern) {
                if (! array_any(array_keys($routes), fn (string $name): bool => Str::is($pattern, $name))) {
                    $wrong[$pattern] = 'no such route';
                } elseif (isset(AiReach::TOOLS[$pattern]) || isset(AiReach::MISSING[$pattern])) {
                    $wrong[$pattern] = 'said twice';
                }
            }
        }

        $this->assertSame([], array_filter($wrong), 'AiReach.php in tests/Feature/Mcp/Support says these and they are not so. Take out the line of a route that is gone.');
    }

    public function test_every_field_of_a_form_a_tool_stands_for_reaches_the_tool(): void
    {
        $wrong = [];
        $met = [];

        $routes = $this->routes();

        foreach (array_intersect_key(AiReach::TOOLS, $routes) as $name => $named) {
            $arguments = array_merge(...array_map(fn (string $tool): array => $this->arguments($tool), $named));

            foreach ($this->fields($routes[$name]) as $field) {
                $missing = array_find(["{$name}:{$field}", $name.':'.Str::before($field, '.'), $field], fn (string $key): bool => isset(AiReach::MISSING_FIELDS[$key]));
                if ($missing !== null) {
                    $met[$missing] = true;

                    continue;
                }
                $key = isset(AiReach::FIELDS[$name][$field]) ? $name : '*';
                $to = AiReach::FIELDS[$key][$field] ?? null;
                $met["{$key} {$field}"] = true;
                if ($to === null || (is_string($to) && ! in_array($to, $arguments, true))) {
                    $wrong[] = "{$name}: {$field}".($to === null ? '' : " (no tool of the route takes {$to})");
                }
            }
        }

        $this->assertSame([], $wrong, 'These fields of a form are given to no tool, and nobody has said why.'.sprintf(self::HOW, 'MISSING_FIELDS'));
        $this->assertSame([], array_values(array_diff([
            ...array_keys(AiReach::MISSING_FIELDS),
            ...collect(AiReach::FIELDS)->flatMap(fn (array $fields, string $route): array => array_map(fn (string $field): string => "{$route} {$field}", array_keys($fields)))->all(),
        ], array_keys($met))), 'No form has these fields any more: take the lines out of AiReach.');
    }

    public function test_the_keys_modern_is_given_of_a_post_are_in_the_answer_of_its_tool(): void
    {
        $wrong = [];
        $met = [];

        foreach ($this->shown() as $kind => [$keys, $tool, $path]) {
            $answers = array_keys($this->answer($tool, $path));

            foreach ($keys as $key) {
                if (isset(AiReach::MISSING_SHOWN["{$kind}:{$key}"])) {
                    $met["{$kind}:{$key}"] = true;

                    continue;
                }
                $from = isset(AiReach::SHOWN[$kind][$key]) ? $kind : '*';
                $to = AiReach::SHOWN[$from][$key] ?? null;
                $met["{$from} {$key}"] = true;
                if ($to === null || (is_string($to) && ! in_array($to, $answers, true))) {
                    $wrong[] = "{$kind}: {$key}".($to === null ? '' : " ({$tool} does not answer {$to})");
                }
            }
        }

        $this->assertSame([], $wrong, 'Modern shows these and no answer of a tool has them, and nobody has said why.'.sprintf(self::HOW, 'MISSING_SHOWN'));
        $this->assertSame([], array_values(array_diff([
            ...array_keys(AiReach::MISSING_SHOWN),
            ...collect(AiReach::SHOWN)->flatMap(fn (array $keys, string $kind): array => array_map(fn (string $key): string => "{$kind} {$key}", array_keys($keys)))->all(),
        ], array_keys($met))), 'Modern shows these no more: take the lines out of AiReach.');
    }

    public function test_what_a_notification_leads_to_can_be_opened(): void
    {
        $cases = array_map(fn (NotificationTargetType $type): string => $type->name, NotificationTargetType::cases());

        $this->assertEqualsCanonicalizing($cases, [...array_keys(AiReach::NOTIFIED), ...array_keys(AiReach::MISSING_NOTIFIED)], 'NOTIFIED and MISSING_NOTIFIED are to name every NotificationTargetType once.'.sprintf(self::HOW, 'MISSING_NOTIFIED'));
        foreach (AiReach::NOTIFIED as $type => $tool) {
            $this->assertTrue($tool instanceof WithoutAi || isset($this->tools()[$tool]), "{$type}: no such tool.");
        }
    }

    /** @return array<string, McpTool> tool name => tool */
    private function tools(): array
    {
        static $tools = null;

        return $tools ??= collect(OpenPneServer::TOOLS)->mapWithKeys(fn (string $class): array => [app($class)->name() => app($class)])->all();
    }

    /** @return array<string, RoutingRoute> the named routes outside the panel, without the addresses of OpenPNE 3 that redirect */
    private function routes(): array
    {
        return collect(Route::getRoutes()->getRoutesByName())
            // Kept under an empty name once the routes are compiled, as they are from the second test of a process on.
            ->reject(fn (RoutingRoute $route, string $name): bool => $name === '' || self::ofThePanel($route) || self::redirects($route) || Str::startsWith($name, 'storage.'))
            ->all();
    }

    private static function ofThePanel(RoutingRoute $route): bool
    {
        return Str::is(['admin', 'admin/*'], $route->uri());
    }

    /** An address of OpenPNE 3: named so, or one it had for phones, and without a controller, since all it does is lead on. */
    private static function redirects(RoutingRoute $route): bool
    {
        return $route->getActionName() === 'Closure'
            && (Str::is(['compat.*', '*.compat', '*_compat'], (string) $route->getName()) || Str::startsWith($route->uri(), 'm/'));
    }

    private function without(string $name): ?WithoutAi
    {
        foreach (AiReach::WITHOUT as [$why, $patterns]) {
            if (Str::is($patterns, $name)) {
                return $why;
            }
        }

        return null;
    }

    /**
     * The names a form sends, those it has a rule for and those its class reads by hand: `poll.question` for a field within one, and nothing for the one around it or for a list's items.
     *
     * @return list<string>
     */
    private function fields(RoutingRoute $route): array
    {
        [$class, $method] = array_pad(explode('@', $route->getActionName()), 2, '__invoke');
        $parameters = $class === 'Closure' || ! class_exists($class) ? [] : (new ReflectionMethod($class, $method))->getParameters();
        $types = [];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            $types[$parameter->getName()] = $type instanceof ReflectionNamedType ? $type->getName() : '';
        }
        $names = [];

        foreach (array_filter($types, fn (string $type): bool => is_subclass_of($type, FormRequest::class)) as $form) {
            $request = $form::create('/', 'POST');
            $bound = (clone $route)->bind($request);
            foreach ($route->parameterNames() as $name) {
                $model = $types[$name] ?? '';
                $bound->setParameter($name, is_subclass_of($model, Model::class) ? $model::factory()->create() : 1);
            }
            $member = Member::factory()->create();
            $request->setContainer(app())->setUserResolver(fn (): Member => $member)->setRouteResolver(fn (): RoutingRoute => $bound);
            foreach (array_keys(app()->call([$request, 'rules'])) as $rule) {
                $names[] = (string) preg_replace('/\.\*(?=\.|$)/', '', (string) $rule);
            }
            array_push($names, ...$this->readByHand($form));
        }
        $names = array_unique($names);

        return array_values(array_filter($names, fn (string $name): bool => ! array_any($names, fn (string $other): bool => str_starts_with($other, $name.'.'))));
    }

    /**
     * The fields a form's class, its parents in the application and its traits ask for by name, with a rule or without.
     *
     * @param  class-string  $form
     * @return list<string>
     */
    private function readByHand(string $form): array
    {
        $names = [];
        foreach ([$form, ...class_parents($form), ...class_uses_recursive($form)] as $class) {
            if (str_starts_with($class, 'App\\')) {
                preg_match_all('/\$this->(?:array|boolean|date|enum|file|filled|float|has|hasFile|input|integer|str|string)\(\'([\w.]+)\'/', (string) file_get_contents((string) (new ReflectionClass($class))->getFileName()), $found);
                array_push($names, ...$found[1]);
            }
        }

        return $names;
    }

    /** @return array<string, array{list<string>, string, string}> kind => what Modern is given, the tool that reads it, and where in the answer */
    private function shown(): array
    {
        $viewer = Member::factory()->create();
        $message = $this->say($group = $this->group(), $viewer, 'Hello');
        $member = [];
        config()->set('openpne.surface_mode', 'modern_only');
        $this->actingAs($viewer)->get(route('member.profile.show', Member::factory()->create()))
            ->assertInertia(function (AssertableInertia $page) use (&$member): void {
                $member = $page->toArray()['props']['profile'];
            });

        return array_map(fn (array $kind): array => [array_keys($kind[0]), $kind[1], $kind[2]], [
            'diary' => [DiarySerializer::detail(Diary::factory()->create(), $viewer, []), 'read-diary', 'diary'],
            'diary comment' => [DiarySerializer::comment(DiaryComment::factory()->create(), $viewer, []), 'read-diary', 'diary.comments'],
            'topic' => [GroupTopicSerializer::detail(GroupTopic::factory()->create(), $viewer, []), 'read-topic', 'topic'],
            'topic comment' => [GroupTopicSerializer::comment(GroupTopicComment::factory()->create(), $viewer, []), 'read-topic', 'topic.comments'],
            'event' => [GroupEventSerializer::detail(GroupEvent::factory()->create(), $viewer, []), 'read-event', 'event'],
            'event comment' => [GroupEventSerializer::comment(GroupEventComment::factory()->create(), $viewer, []), 'read-event', 'event.comments'],
            'timeline post' => [TimelinePostSerializer::entry(TimelinePost::factory()->create(), $viewer, []), 'read-timeline-post', 'post'],
            'talk message' => [GroupMessageSerializer::message($message, GroupTalkPermissions::for($group, $viewer), [], []), 'read-talk-messages', 'messages'],
            'direct message' => [ConversationMessageSerializer::message(DirectMessage::factory()->create(), $viewer), 'read-direct-messages', 'messages'],
            'member' => [$member, 'read-member-profile', 'member'],
        ]);
    }

    /** @return list<string> */
    private function arguments(string $tool): array
    {
        return array_keys(JsonSchema::object($this->tools()[$tool]->referenceSchema(...))->toArray()['properties'] ?? []);
    }

    /** @return array<string, mixed> the keys at a place in what the tool declares it answers */
    private function answer(string $tool, string $path): array
    {
        $at = JsonSchema::object($this->tools()[$tool]->outputSchema(...))->toArray();
        foreach (explode('.', $path) as $key) {
            $at = $at['properties'][$key];
            $at = $at['items'] ?? $at;
        }

        return $at['properties'];
    }
}
