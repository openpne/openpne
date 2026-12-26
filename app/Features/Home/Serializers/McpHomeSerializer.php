<?php

declare(strict_types=1);

namespace App\Features\Home\Serializers;

use App\Features\Home\HomeBlocks;
use App\Features\Profile\Data\BirthdayMembers;
use App\Models\Member;
use App\Support\ModernHome;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

/**
 * The front page without its addresses and pictures (docs/internals/mcp.md, "The front page"). Made from what the page is given
 * ({@see HomeIssueSerializer}), so that a headline, an order and what is withheld cannot differ from what the member sees.
 */
class McpHomeSerializer
{
    /**
     * @param  array{issue: array<string, mixed>|null, prev: array{date: string}|null, next: array{date: string}|null}  $page
     * @param  array<string, mixed>|null  $recent  the posts a site shows before its first issue
     * @param  array{day: string, years: int, story: array<string, mixed>}|null  $onThisDay
     * @return array<string, mixed>
     */
    public static function page(array $page, ?array $recent, ?BirthdayMembers $birthdays, ?string $notice, ?array $onThisDay = null): array
    {
        $issue = $page['issue'];
        $shown = array_column(HomeBlocks::of(ModernHome::Issue), 'shown', 'id');
        $rows = fn (string $block, string $key): array => ($shown[$block] ?? true) ? ($issue[$key] ?? $recent[$key] ?? []) : [];

        return [
            'today' => now()->format('Y-m-d'),
            'date' => $issue['date'] ?? null,
            'covers' => $issue === null ? null : $issue['bornDays'],
            'isCurrent' => $issue['isCurrent'] ?? true,
            'previousDate' => $page['prev']['date'] ?? null,
            'nextDate' => $page['next']['date'] ?? null,
            'notice' => $notice,
            'birthdays' => $birthdays === null || ! ($shown['birthdays'] ?? true) ? [] : $birthdays->members->map(self::member(...))->values()->all(),
            'moreBirthdays' => $birthdays === null || ! ($shown['birthdays'] ?? true) ? 0 : $birthdays->more,
            'onThisDay' => $onThisDay === null || ! ($shown['onThisDay'] ?? true) ? null : [
                'date' => $onThisDay['day'],
                'yearsAgo' => $onThisDay['years'],
                'post' => self::story($onThisDay['story']),
            ],
            'stories' => array_map(self::story(...), $rows('stories', 'stories')),
            'talk' => array_map(self::talk(...), $rows('talk', 'talkBursts')),
            'upcomingEvents' => array_map(self::event(...), $rows('upcomingEvents', 'upcomingEvents')),
            'newcomers' => array_map(self::person(...), $rows('newcomers', 'newcomers')),
            'newGroups' => array_map(self::group(...), $rows('newGroups', 'newGroups')),
        ];
    }

    /** @return array{memberId: int, name: string, isAi: bool} */
    private static function member(Member $member): array
    {
        return ['memberId' => (int) $member->getKey(), 'name' => $member->name, 'isAi' => $member->isAiAccount()];
    }

    /**
     * @param  array{id: int, name: string, isAi: bool}  $ref
     * @return array{memberId: int, name: string, isAi: bool}
     */
    private static function person(array $ref): array
    {
        return ['memberId' => (int) $ref['id'], 'name' => $ref['name'], 'isAi' => $ref['isAi']];
    }

    /**
     * @param  array{id: int, name: string}  $ref
     * @return array{groupId: int, name: string}
     */
    private static function group(array $ref): array
    {
        return ['groupId' => (int) $ref['id'], 'name' => $ref['name']];
    }

    /**
     * @param  array<string, mixed>  $story
     * @return array<string, mixed>
     */
    private static function story(array $story): array
    {
        return [
            'kind' => $story['kind'],
            'id' => $story['id'],
            'headline' => $story['headline'],
            'excerpt' => $story['dek'],
            'author' => $story['author'] === null ? null : self::person($story['author']),
            'group' => $story['group'] === null ? null : self::group($story['group']),
            'commentCount' => $story['commentCount'],
            'createdAt' => $story['createdAt'],
        ];
    }

    /**
     * @param  array<string, mixed>  $burst
     * @return array<string, mixed>
     */
    private static function talk(array $burst): array
    {
        return [
            ...self::group($burst['group']),
            'messageCount' => $burst['count'],
            'lastMessages' => array_map(fn (array $message): array => [
                'id' => $message['id'],
                'body' => $message['body'],
                'imageCount' => count($message['images']),
                'author' => $message['author'] === null ? null : self::person($message['author']),
                'createdAt' => $message['createdAt'],
            ], $burst['messages']),
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private static function event(array $event): array
    {
        return [
            'eventId' => $event['id'],
            'title' => $event['name'],
            'date' => $event['openDate'],
            'startTime' => $event['openTime'],
            'group' => self::group($event['group']),
            'participantCount' => $event['participantCount'],
        ];
    }

    /** @return array<string, Type> */
    public static function schema(JsonSchema $schema): array
    {
        $person = fn (): ObjectType => $schema->object([
            'memberId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'isAi' => $schema->boolean()->required(),
        ]);
        $group = fn (): ObjectType => $schema->object(['groupId' => $schema->integer()->required(), 'name' => $schema->string()->required()]);
        $day = fn (): Type => $schema->string();
        $story = fn (): ObjectType => $schema->object([
            'kind' => $schema->string()->enum(['diary', 'timeline', 'topic', 'event'])->required(),
            'id' => $schema->integer()->required()->description('What read-diary, read-timeline-post, read-topic or read-event takes, by its kind.'),
            'headline' => $schema->string()->required(),
            'excerpt' => $schema->string()->required(),
            'author' => $person()->nullable()->required(),
            'group' => $group()->nullable()->required(),
            'commentCount' => $schema->integer()->required(),
            'createdAt' => $schema->string()->required(),
        ]);

        return [
            'today' => $day()->required()->description('The day it is on the site\'s clock, for what members call today or tomorrow.'),
            'date' => $day()->nullable()->required()->description('The day the issue is dated, as YYYY-MM-DD; null on a site without an issue yet, where stories and talk are the newest there are.'),
            'covers' => $schema->object(['from' => $day()->required(), 'to' => $day()->required()])->nullable()->required()->description('The days what is in it was posted on. A day runs from 06:00 to 06:00 on the site\'s clock.'),
            'isCurrent' => $schema->boolean()->required()->description('Whether it is the newest there could be by now. false for an older issue, and for the newest when the days since had nothing to tell.'),
            'previousDate' => $day()->nullable()->required()->description('The issue before this one: hand it back as date.'),
            'nextDate' => $day()->nullable()->required(),
            'notice' => $schema->string()->nullable()->required()->description('What the administrators have put at the top of the site; with the newest issue alone.'),
            'birthdays' => $schema->array()->items($person())->required()->description('Whose birthday is today, of those who show it to everyone; with the newest issue alone.'),
            'moreBirthdays' => $schema->integer()->required()->description('How many more have their birthday today than are named.'),
            'onThisDay' => $schema->object([
                'date' => $day()->required()->description('The day it was written, or an event was held.'),
                'yearsAgo' => $schema->integer()->required(),
                'post' => $story()->required(),
            ])->nullable()->required()->description('One post of the same day, or of the week before it, some years ago; with the newest issue alone. It is old: do not tell it as news.'),
            'stories' => $schema->array()->items($story())->required(),
            'talk' => $schema->array()->items($schema->object([
                'groupId' => $schema->integer()->required(),
                'name' => $schema->string()->required(),
                'messageCount' => $schema->integer()->required()->description('How much was said in the days covered.'),
                'lastMessages' => $schema->array()->items($schema->object([
                    'id' => $schema->integer()->required()->description('read-talk-messages opens there with mode=around.'),
                    'body' => $schema->string()->required(),
                    'imageCount' => $schema->integer()->required(),
                    'author' => $person()->nullable()->required(),
                    'createdAt' => $schema->string()->required(),
                ]))->required(),
            ]))->required()->description('The groups talked in most, each with the end of what was said.'),
            'upcomingEvents' => $schema->array()->items($schema->object([
                'eventId' => $schema->integer()->required(),
                'title' => $schema->string()->required(),
                'date' => $schema->string()->required(),
                'startTime' => $schema->string()->nullable()->required(),
                'group' => $group()->required(),
                'participantCount' => $schema->integer()->required(),
            ]))->required()->description('Chosen when the issue was made: an event added since is in list-events alone.'),
            'newcomers' => $schema->array()->items($person())->required(),
            'newGroups' => $schema->array()->items($group())->required(),
        ];
    }
}
