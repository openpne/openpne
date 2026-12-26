<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\Queries\ListMemberGroups;
use App\Features\Group\Queries\SearchGroups;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** The site's group search with no word in it, or one member's list of groups, so it tells no more than those screens do. */
#[Name('list-groups')]
#[Title('List groups')]
#[Description('Every group of the site, the newest first, one page at a time. The lists of topics, events and talk rooms cover only the groups you have joined unless you name one; here you find the others. readable says whether you may read a group\'s topics, events and talk, joined or not: hand its groupId to list-topics, list-events (sort=active for past ones too) and read-talk-messages. To find a group by its name, search is quicker. With member_id, the groups that member is in. read-group has the whole description and who runs it.')]
#[IsReadOnly]
#[Spends(MemberBudget::Search)]
#[AsMember]
class ListGroupsTool extends McpTool
{
    private const MAX_PAGE = 1_000_000;

    private const DESCRIPTION_LENGTH = 100;

    public function features(): array
    {
        return [Feature::Group];
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Groups per page' => SearchGroups::PER_PAGE, 'Characters of a description' => self::DESCRIPTION_LENGTH];
    }

    public function handle(Request $request, SearchGroups $groups, ListMemberGroups $of): Response|ResponseFactory
    {
        $validated = $request->validate([
            'member_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
        ]);
        $member = $this->member($request);

        $subject = isset($validated['member_id']) ? Member::query()->find((int) $validated['member_id']) : null;
        if (isset($validated['member_id']) && ($subject === null || Gate::forUser($member)->denies('access', $subject))) {
            return Response::error('No such member, or not one you may see.');
        }

        if (($throttled = $this->overBudget($member, MemberBudget::Search)) !== null) {
            return $throttled;
        }

        // Resolved here: a null page sends paginate() to the HTTP request's own page input.
        $number = (int) ($validated['page'] ?? 1);
        $page = $subject === null ? $groups(page: $number) : $of($subject, page: $number);
        $joined = GroupMember::query()->where('member_id', $member->getKey())
            ->whereIn('group_id', $page->getCollection()->modelKeys())->pluck('group_id')->all();

        return Response::structured([
            'groups' => $page->getCollection()->map(static fn (Group $group): array => [
                'groupId' => (int) $group->getKey(),
                'name' => $group->name,
                'description' => self::excerpt((string) $group->description),
                'memberCount' => (int) $group->getAttribute('members_count'),
                'joined' => $isIn = in_array($group->getKey(), $joined, true),
                'readable' => $isIn || $group->topic_read_access === TopicReadAccess::Everyone,
            ])->all(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    /** By characters: Str::limit() counts a full-width one as two. */
    private static function excerpt(string $description): string
    {
        $text = Str::squish($description);

        return mb_strlen($text) > self::DESCRIPTION_LENGTH ? mb_substr($text, 0, self::DESCRIPTION_LENGTH).'…' : $text;
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)->description('A member whose groups to list; omit for every group of the site.'),
            'page' => $schema->integer()->min(1)->max(self::MAX_PAGE)->default(1)->description('The page to read; ask for the next one while hasMore is true.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'groups' => $schema->array()->required()->items($schema->object([
                'groupId' => $schema->integer()->required(),
                'name' => $schema->string()->required(),
                'description' => $schema->string()->required(),
                'memberCount' => $schema->integer()->required(),
                'joined' => $schema->boolean()->required(),
                'readable' => $schema->boolean()->required()->description('Whether you may read its topics, events and talk.'),
            ])),
            'page' => $schema->integer()->required(),
            'hasMore' => $schema->boolean()->required(),
        ];
    }
}
