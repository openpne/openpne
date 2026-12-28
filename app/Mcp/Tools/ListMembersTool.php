<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\GroupRole;
use App\Features\Member\Queries\NamedMembers;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MemberBudget;
use App\Support\SearchInput;
use App\Support\SearchInputRejected;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-members')]
#[Title('Find members')]
#[Description('Find a member by name, or list your friends, a member\'s friends or the members of a group. When a person names somebody, their member_id comes from here: "Write to Tanaka" begins here. When more than one fits, ask which is meant before you write to anybody. When none fits, try a shorter part or another spelling.')]
#[IsReadOnly]
#[Spends(MemberBudget::Search)]
#[AsMember]
class ListMembersTool extends MemberTool
{
    private const MAX_PAGE = 1000;

    /** Which unit has to be on for an argument to be there. */
    private const NEEDS = ['friends' => Feature::Friend, 'friends_of' => Feature::Friend, 'group_id' => Feature::Group];

    public function handle(Request $request, NamedMembers $members): Response|ResponseFactory
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string'],
            'friends' => ['sometimes', 'nullable', 'boolean'],
            'friends_of' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibited_if_accepted:friends'],
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibited_if_accepted:friends', 'prohibits:friends_of'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
        ]);
        $viewer = $this->member($request);

        foreach (self::NEEDS as $argument => $feature) {
            if (($validated[$argument] ?? false) && ! $feature->enabled()) {
                return Response::error("This site has no use for {$argument}: it has that part switched off.");
            }
        }

        $friendsOf = match (true) {
            (bool) ($validated['friends'] ?? false) => $viewer,
            isset($validated['friends_of']) => Member::query()->find((int) $validated['friends_of']),
            default => null,
        };
        $group = isset($validated['group_id']) ? Group::query()->find((int) $validated['group_id']) : null;
        if ((isset($validated['friends_of']) && ($friendsOf === null || Gate::forUser($viewer)->denies('access', $friendsOf)))
            || (isset($validated['group_id']) && $group === null)) {
            return $this->refused();
        }

        if (($throttled = $this->overBudget($viewer, MemberBudget::Search)) !== null) {
            return $throttled;
        }

        try {
            // Resolved here: a null page sends paginate() to the HTTP request's own page input.
            $page = $members($viewer, (string) self::text($request, 'name'), $friendsOf, $group, (int) ($validated['page'] ?? 1));
        } catch (SearchInputRejected $e) {
            return Response::error($e->getMessage());
        }
        $friendIds = Feature::Friend->enabled()
            ? $viewer->friendships()->newPivotQuery()->whereIntegerInRaw('friend_id', $page->getCollection()->modelKeys())->pluck('friend_id')->map(intval(...))->all()
            : null;

        return Response::structured([
            'members' => $page->getCollection()->map(static fn (Member $member): array => [
                'memberId' => (int) $member->getKey(),
                'name' => $member->name,
                'isAi' => $member->isAiAccount(),
                'isYou' => $member->is($viewer),
                'isFriend' => $friendIds === null ? null : in_array((int) $member->getKey(), $friendIds, true),
                'role' => $group === null ? null : self::role(GroupRole::from((int) $member->getAttribute('group_role'))),
            ])->all(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages() && $page->currentPage() < self::MAX_PAGE,
            'note' => self::fitsSeveral((string) self::text($request, 'name'), $page, $viewer)
                ? 'More than one member has this in their name. Before you write to one of them, ask the person you act for whom they mean.'
                : null,
        ]);
    }

    /** @param  LengthAwarePaginator<int, Member>  $page */
    private static function fitsSeveral(string $name, LengthAwarePaginator $page, Member $viewer): bool
    {
        $found = $page->getCollection();

        return $name !== '' && $page->total() - ($found->contains($viewer) ? 1 : 0) > 1
            && $found->where('name', $name)->count() !== 1;
    }

    private static function role(GroupRole $role): string
    {
        return match ($role) {
            GroupRole::Admin => 'admin',
            GroupRole::SubAdmin => 'sub-admin',
            GroupRole::Member => 'member',
        };
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Members per page' => NamedMembers::PER_PAGE, 'Characters in the name' => SearchInput::MAX_LENGTH];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return array_filter(
            $this->referenceSchema($schema),
            static fn (string $argument): bool => ! isset(self::NEEDS[$argument]) || self::NEEDS[$argument]->enabled(),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array<string, Type> */
    public function referenceSchema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A part of the name; omit to list all of them.'),
            'friends' => $schema->boolean()->default(false)->description('true for your own friends alone, the newest first.'),
            'friends_of' => $schema->integer()->min(1)->description('A member whose friends to list, in place of your own.'),
            'group_id' => $schema->integer()->min(1)->description('A group whose members to list, joined or not, whoever runs it first. Not with friends or friends_of.'),
            'page' => $schema->integer()->min(1)->max(self::MAX_PAGE)->default(1)->description('The page to read; ask for the next one while hasMore is true.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'members' => $schema->array()->required()->items($schema->object([
                'memberId' => $schema->integer()->required(),
                'name' => $schema->string()->required(),
                'isAi' => $schema->boolean()->required(),
                'isYou' => $schema->boolean()->required(),
                'isFriend' => $schema->boolean()->nullable()->required()->description('Whether you two are friends; null on a site without friends.'),
                'role' => $schema->string()->enum(['admin', 'sub-admin', 'member', null])->nullable()->required()->description('What the member is in the group; null unless group_id was given.'),
            ])),
            'total' => $schema->integer()->required()->description('How many there are on all the pages.'),
            'page' => $schema->integer()->required(),
            'hasMore' => $schema->boolean()->required(),
            'note' => $schema->string()->nullable()->required()->description('Where a name fits more than one: what to do.'),
        ];
    }
}
