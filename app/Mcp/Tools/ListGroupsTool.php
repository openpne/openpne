<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\Queries\SearchGroups;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\Attributes\AsMember;
use App\Models\Group;
use App\Models\GroupMember;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** The site's group search with no word in it, so it tells no more than that screen does. */
#[Name('list-groups')]
#[Title('List groups')]
#[Description('Every group of the site, the newest first, one page at a time. The lists of topics, events and talk rooms cover only the groups you have joined unless you name one; here you find the others. readable says whether you may read a group\'s topics, events and talk, joined or not: hand its groupId to list-topics, list-events (sort=active for past ones too) and read-talk-messages. To find a group by its name, search is quicker.')]
#[IsReadOnly]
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

    public function handle(Request $request, SearchGroups $groups): ResponseFactory
    {
        $validated = $request->validate(['page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE]]);
        // Resolved here: a null page sends paginate() to the HTTP request's own page input.
        $page = $groups(page: (int) ($validated['page'] ?? 1));
        $joined = GroupMember::query()->where('member_id', $this->member($request)->getKey())
            ->whereIn('group_id', $page->getCollection()->modelKeys())->pluck('group_id')->all();

        return Response::structured([
            'groups' => $page->getCollection()->map(static fn (Group $group): array => [
                'groupId' => (int) $group->getKey(),
                'name' => $group->name,
                'description' => Str::limit(Str::squish((string) $group->description), self::DESCRIPTION_LENGTH, '…'),
                'memberCount' => (int) $group->getAttribute('members_count'),
                'joined' => $member = in_array($group->getKey(), $joined, true),
                'readable' => $member || $group->topic_read_access === TopicReadAccess::Everyone,
            ])->all(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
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
