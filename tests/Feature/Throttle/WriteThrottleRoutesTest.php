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

    /** A member's writes that carry no limit. A new route goes above, unless it is of one of these kinds. */
    private const UNLIMITED = [
        // Each takes away one thing, or answers one request, and a second press finds nothing left to do.
        'block.remove.submit', 'diary.comment.delete', 'diary.delete', 'friend.reject', 'friend.unlink.submit',
        'group.calendar.delete', 'group.calendar.own.delete', 'group.cover.destroy', 'group.delete', 'group.events.comment.delete',
        'group.events.delete', 'group.members.drop', 'group.members.transfer.accept', 'group.members.transfer.reject', 'group.quit',
        'group.stickers.delete', 'group.talk.delete', 'group.todo.delete', 'group.todo.lists.delete', 'group.topics.comment.delete', 'group.topics.delete', 'member.avatar.destroy',
        'member.config.ai.groups.quit', 'member.config.devices.destroy', 'member.config.devices.destroy_others', 'member.cover.destroy',
        'member.invite_link.destroy', 'message.bulk', 'message.chat.delete', 'message.chat.withdrawn.delete', 'message.receive.trash',
        'message.send.trash', 'message.trash.purge', 'message.trash.restore', 'notifications.center.friendReject', 'polls.delete',
        'push.subscriptions.destroy', 'timeline.delete', 'upload_file.destroy',
        // Set over what was there, one value of the member's or of a group they run.
        'block.add', 'group.members.appoint', 'group.members.demote', 'group.stickers.update',
        'group.talk.notify', 'home.look_back.omit', 'home.look_back.restore', 'locale.switch', 'member.avatar.color',
        'member.config.admin_bar.hide', 'member.config.admin_bar.show', 'member.config.age', 'member.config.autoplay', 'member.config.diary',
        'member.config.first_steps', 'member.config.look_back', 'member.config.notifications', 'member.config.notifications.push',
        'member.config.profile_visibility', 'member.config.row_actions_hint', 'member.config.surface',
        // Sent by the screens on their own as a member reads.
        'compose.editor', 'group.talk.read', 'message.chat.read', 'message.chat.withdrawn.read', 'notifications.open', 'notifications.readAll',
    ];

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
            'group.todo.done' => ['group.todo.done', 'throttle:reaction'],
            'group.todo.import' => ['group.todo.import', 'throttle:posting'],
            'group.todo.lists.order' => ['group.todo.lists.order', 'throttle:reaction'],
            'group.todo.lists.store' => ['group.todo.lists.store', 'throttle:posting'],
            'group.todo.lists.update' => ['group.todo.lists.update', 'throttle:posting'],
            'group.todo.order' => ['group.todo.order', 'throttle:reaction'],
            'group.todo.own.order' => ['group.todo.own.order', 'throttle:reaction'],
            'group.todo.own.import' => ['group.todo.own.import', 'throttle:posting'],
            'group.todo.own.store' => ['group.todo.own.store', 'throttle:posting'],
            'group.todo.people' => ['group.todo.people', 'throttle:mention-search'],
            'group.todo.star' => ['group.todo.star', 'throttle:reaction'],
            'group.todo.store' => ['group.todo.store', 'throttle:posting'],
            'group.todo.store_from_message' => ['group.todo.store_from_message', 'throttle:posting'],
            'group.todo.take' => ['group.todo.take', 'throttle:reaction'],
            'group.todo.update' => ['group.todo.update', 'throttle:posting'],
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
            'group.talk.reactions.store' => ['group.talk.reactions.store', 'throttle:reaction'],
            'group.talk.saved.store' => ['group.talk.saved.store', 'throttle:reaction'],
            'group.talk.saved.delete' => ['group.talk.saved.delete', 'throttle:reaction'],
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
            'member.avatar.update' => ['member.avatar.update', 'throttle:posting'],
            'member.cover.update' => ['member.cover.update', 'throttle:posting'],
            'member.profile.update' => ['member.profile.update', 'throttle:posting'],
            'group.save' => ['group.save', 'throttle:posting'],
            'group.cover.update' => ['group.cover.update', 'throttle:posting'],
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

    public function test_every_reactor_list_route_carries_the_read_limiter(): void
    {
        $listed = [];
        foreach (Route::getRoutes() as $route) {
            if (preg_match('/(ReactionController@(index|indexComment)|PollController@voters)$/', $route->getActionName()) === 1) {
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

    public function test_every_write_of_a_member_carries_a_limit_or_is_listed_as_going_without(): void
    {
        $without = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = array_filter($route->gatherMiddleware(), 'is_string');
            $limited = array_filter($middleware, static fn (string $name): bool => str_contains(strtolower($name), 'throttle'));
            // The admin panel's belong to a handful of trusted people, and a route of every method only leads elsewhere.
            $writes = array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']);
            if ($writes === [] || in_array('OPTIONS', $route->methods(), true) || str_starts_with($route->uri(), 'admin') || $limited !== []) {
                continue;
            }
            $without[] = $route->getName() ?? $route->uri();
        }
        sort($without);
        $listed = self::UNLIMITED;
        sort($listed);

        $this->assertSame($listed, $without, 'A route that writes carries no limiter and is not in UNLIMITED above, or the other way round.');
    }
}
