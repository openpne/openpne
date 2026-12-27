<?php

namespace Tests\Feature\Throttle;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pins the named limiter on the routes listed below, so a route edit that drops one of these
 * throttles fails here rather than silently in production.
 */
class WriteThrottleRoutesTest extends TestCase
{
    /** The limiters AppServiceProvider::configureRateLimiting() builds with writeLimiter(). */
    private const LIMITERS = ['posting', 'preview', 'mention-search', 'direct-message-send', 'friend-request', 'group-join', 'reaction', 'reaction-read', 'search'];

    /** @return array<string, array{string, string}> */
    public static function throttledRoutes(): array
    {
        // route name => expected throttle middleware
        return [
            'diary.store' => ['diary.store', 'throttle:posting'],
            'diary.update' => ['diary.update', 'throttle:posting'],
            'diary.comment.store' => ['diary.comment.store', 'throttle:posting'],
            'group.topics.store' => ['group.topics.store', 'throttle:posting'],
            'group.topics.update' => ['group.topics.update', 'throttle:posting'],
            'group.topics.comment.store' => ['group.topics.comment.store', 'throttle:posting'],
            'group.events.store' => ['group.events.store', 'throttle:posting'],
            'group.events.update' => ['group.events.update', 'throttle:posting'],
            'group.events.comment.store' => ['group.events.comment.store', 'throttle:posting'],
            'group.events.participation.store' => ['group.events.participation.store', 'throttle:posting'],
            'group.events.participation.delete' => ['group.events.participation.delete', 'throttle:posting'],
            'group.events.waiting.store' => ['group.events.waiting.store', 'throttle:posting'],
            'group.events.waiting.delete' => ['group.events.waiting.delete', 'throttle:posting'],
            'group.events.non_members.store' => ['group.events.non_members.store', 'throttle:posting'],
            'group.events.non_members.delete' => ['group.events.non_members.delete', 'throttle:posting'],
            'group.calendar.change_day' => ['group.calendar.change_day', 'throttle:posting'],
            'group.calendar.own.change_day' => ['group.calendar.own.change_day', 'throttle:posting'],
            'group.calendar.own.skip' => ['group.calendar.own.skip', 'throttle:posting'],
            'group.calendar.own.store' => ['group.calendar.own.store', 'throttle:posting'],
            'group.calendar.own.update' => ['group.calendar.own.update', 'throttle:posting'],
            'group.calendar.skip' => ['group.calendar.skip', 'throttle:posting'],
            'group.calendar.store' => ['group.calendar.store', 'throttle:posting'],
            'group.calendar.store_from_message' => ['group.calendar.store_from_message', 'throttle:posting'],
            'group.calendar.update' => ['group.calendar.update', 'throttle:posting'],
            'timeline.store' => ['timeline.store', 'throttle:posting'],
            'upload_file.store' => ['upload_file.store', 'throttle:posting'],
            'timeline.reply.store' => ['timeline.reply.store', 'throttle:posting'],
            'timeline.update' => ['timeline.update', 'throttle:posting'],
            'group.talk.update' => ['group.talk.update', 'throttle:posting'],
            'group.talk.store' => ['group.talk.store', 'throttle:posting'],
            'compose.preview' => ['compose.preview', 'throttle:preview'],
            'timeline.mention_candidates' => ['timeline.mention_candidates', 'throttle:mention-search'],
            'group.talk.mention_candidates' => ['group.talk.mention_candidates', 'throttle:mention-search'],
            'message.chat.recipients' => ['message.chat.recipients', 'throttle:mention-search'],
            'message.compose.store' => ['message.compose.store', 'throttle:direct-message-send'],
            'message.draft.update' => ['message.draft.update', 'throttle:direct-message-send'],
            'message.chat.store' => ['message.chat.store', 'throttle:direct-message-send'],
            'friend.link' => ['friend.link', 'throttle:friend-request'],
            'friend.accept' => ['friend.accept', 'throttle:friend-request'],
            'notifications.center.friendAccept' => ['notifications.center.friendAccept', 'throttle:friend-request'],
            'group.join' => ['group.join', 'throttle:group-join'],
            'group.members.approve' => ['group.members.approve', 'throttle:group-join'],
            'group.members.decline' => ['group.members.decline', 'throttle:group-join'],
            'member.config.ai.groups.join' => ['member.config.ai.groups.join', 'throttle:group-join'],
            'friend.cancel' => ['friend.cancel', 'throttle:friend-request'],
            'group.join.cancel' => ['group.join.cancel', 'throttle:group-join'],
            'group.members.transfer' => ['group.members.transfer', 'throttle:group-join'],
            'group.members.transfer.cancel' => ['group.members.transfer.cancel', 'throttle:group-join'],
            'member.config.ai.groups.cancel' => ['member.config.ai.groups.cancel', 'throttle:group-join'],
            'group.tools.store' => ['group.tools.store', 'throttle:posting'],
            'group.tools.update' => ['group.tools.update', 'throttle:posting'],
            'group.tools.restore' => ['group.tools.restore', 'throttle:posting'],
            'group.tools.records' => ['group.tools.records', 'throttle:reaction-read'],
            'group.tools.records.add' => ['group.tools.records.add', 'throttle:reaction'],
            'group.tools.rolls.add' => ['group.tools.rolls.add', 'throttle:reaction'],
            'group.tools.records.change' => ['group.tools.records.change', 'throttle:reaction'],
            'group.tools.records.delete' => ['group.tools.records.delete', 'throttle:reaction'],
            'group.talk.reactions.store' => ['group.talk.reactions.store', 'throttle:reaction'],
            'group.talk.reactions.delete' => ['group.talk.reactions.delete', 'throttle:reaction'],
            'linkCard.visibility' => ['linkCard.visibility', 'throttle:reaction'],
            'polls.vote' => ['polls.vote', 'throttle:reaction'],
            'polls.pass' => ['polls.pass', 'throttle:reaction'],
            'polls.close' => ['polls.close', 'throttle:reaction'],
            'polls.reopen' => ['polls.reopen', 'throttle:reaction'],
            'timeline.reactions.store' => ['timeline.reactions.store', 'throttle:reaction'],
            'timeline.reactions.delete' => ['timeline.reactions.delete', 'throttle:reaction'],
            'diary.reactions.store' => ['diary.reactions.store', 'throttle:reaction'],
            'diary.reactions.delete' => ['diary.reactions.delete', 'throttle:reaction'],
            'diary.comment.reactions.store' => ['diary.comment.reactions.store', 'throttle:reaction'],
            'diary.comment.reactions.delete' => ['diary.comment.reactions.delete', 'throttle:reaction'],
            'group.topics.reactions.store' => ['group.topics.reactions.store', 'throttle:reaction'],
            'group.topics.reactions.delete' => ['group.topics.reactions.delete', 'throttle:reaction'],
            'group.topics.comment.reactions.store' => ['group.topics.comment.reactions.store', 'throttle:reaction'],
            'group.topics.comment.reactions.delete' => ['group.topics.comment.reactions.delete', 'throttle:reaction'],
            'group.events.reactions.store' => ['group.events.reactions.store', 'throttle:reaction'],
            'group.events.reactions.delete' => ['group.events.reactions.delete', 'throttle:reaction'],
            'group.events.comment.reactions.store' => ['group.events.comment.reactions.store', 'throttle:reaction'],
            'group.events.comment.reactions.delete' => ['group.events.comment.reactions.delete', 'throttle:reaction'],
            'diary.reactions.index' => ['diary.reactions.index', 'throttle:reaction-read'],
            'diary.comment.reactions.index' => ['diary.comment.reactions.index', 'throttle:reaction-read'],
            'polls.voters' => ['polls.voters', 'throttle:reaction-read'],
            'timeline.reactions.index' => ['timeline.reactions.index', 'throttle:reaction-read'],
            'group.topics.reactions.index' => ['group.topics.reactions.index', 'throttle:reaction-read'],
            'group.topics.comment.reactions.index' => ['group.topics.comment.reactions.index', 'throttle:reaction-read'],
            'group.talk.reactions.index' => ['group.talk.reactions.index', 'throttle:reaction-read'],
            'group.events.reactions.index' => ['group.events.reactions.index', 'throttle:reaction-read'],
            'group.events.comment.reactions.index' => ['group.events.comment.reactions.index', 'throttle:reaction-read'],
            'diary.search' => ['diary.search', 'throttle:search'],
            'diary.list_member' => ['diary.list_member', 'throttle:search'],
            'diary.list_member.archive' => ['diary.list_member.archive', 'throttle:search'],
            'member.search' => ['member.search', 'throttle:search'],
            'search.show' => ['search.show', 'throttle:search'],
            'group.stickers.store' => ['group.stickers.store', 'throttle:posting'],
            'group.search' => ['group.search', 'throttle:search'],
            'group.board_search.in_group' => ['group.board_search.in_group', 'throttle:search'],
            'group.board_search.topics' => ['group.board_search.topics', 'throttle:search'],
            'group.board_search.events' => ['group.board_search.events', 'throttle:search'],
            'group.board_search.form' => ['group.board_search.form', 'throttle:search'],
            'group.topics.search' => ['group.topics.search', 'throttle:search'],
            'group.events.search' => ['group.events.search', 'throttle:search'],
            'group.talk.search' => ['group.talk.search', 'throttle:search'],
        ];
    }

    #[DataProvider('throttledRoutes')]
    public function test_route_carries_its_named_throttle(string $name, string $throttle): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertInstanceOf(RoutingRoute::class, $route, "route [{$name}] is not registered");

        $this->assertContains($throttle, $route->gatherMiddleware(), "route [{$name}] lost [{$throttle}]");
    }

    public function test_every_list_read_again_and_again_carries_the_read_limiter(): void
    {
        $listed = [];
        foreach (Route::getRoutes() as $route) {
            if (preg_match('/(ReactionController@(index|indexComment)|PollController@voters|GroupToolController@records)$/', $route->getActionName()) === 1) {
                $listed[] = $route->getName();
                $this->assertContains('throttle:reaction-read', $route->gatherMiddleware(), "reactor list route [{$route->getName()}] carries no read limiter");
            }
        }

        sort($listed);
        $expected = array_column(array_filter(self::throttledRoutes(), static fn (array $row): bool => $row[1] === 'throttle:reaction-read'), 0);
        sort($expected);
        $this->assertSame($expected, $listed);
    }

    public function test_every_route_carrying_a_named_limiter_is_listed(): void
    {
        $limiters = array_map(static fn (string $limiter): string => "throttle:{$limiter}", self::LIMITERS);
        $carrying = [];
        foreach (Route::getRoutes() as $route) {
            if (array_intersect(array_filter($route->gatherMiddleware(), 'is_string'), $limiters) !== []) {
                $carrying[] = $route->getName() ?? $route->uri();
            }
        }
        sort($carrying);
        $listed = array_keys(self::throttledRoutes());
        sort($listed);

        $this->assertSame($listed, $carrying, 'A route carries a limiter and is not in throttledRoutes() above, or the other way round.');
    }
}
