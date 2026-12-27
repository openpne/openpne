<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\GroupMembership;
use App\Features\Group\GroupPlace;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\Group\Queries\ShowGroup;
use App\Features\Group\Serializers\GroupSerializer;
use App\Mcp\Attributes\AsMember;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** The group's page, which every member may open: what only its members read is behind the other tools. */
#[Name('read-group')]
#[Title('Read about a group')]
#[Description('What a group says of itself, joined or not: its whole description, who runs it, how many are in it, how one joins, whether you are in it, and which of its talk, calendar, topics and events you may read. list-members with its group_id says who is in it. Joining and leaving are done on the site\'s own screen.')]
#[IsReadOnly]
#[AsMember]
class ReadGroupTool extends McpTool
{
    protected const REFUSED = 'No such group.';

    public function features(): array
    {
        return [Feature::Group];
    }

    public function handle(Request $request, ShowGroup $show): Response|ResponseFactory
    {
        $validated = $request->validate(['group_id' => ['required', 'integer', 'min:1']]);
        $viewer = $this->member($request);
        $group = $show((int) $validated['group_id']);
        if ($group === null) {
            return $this->refused();
        }

        $staff = $group->members()->whereIn('role', [GroupRole::Admin, GroupRole::SubAdmin])->with('member')->orderByDesc('role')->orderBy('id')->get();
        $about = GroupSerializer::about($group, $staff);
        $open = GroupPlace::openSections($group, $viewer);

        return Response::structured([
            'groupId' => (int) $group->getKey(),
            'name' => $group->name,
            'description' => (string) $group->description,
            'category' => $group->category?->name,
            'createdOn' => $about['createdOn'],
            'memberCount' => (int) $group->getAttribute('members_count'),
            'admin' => $about['admin'] === null ? null : self::person($about['admin']),
            'subAdmins' => array_map(self::person(...), $about['subAdmins']),
            'joining' => $group->register_policy->slug(),
            'joined' => $joined = GroupMembership::isMember($group, $viewer),
            'askedToJoin' => ! $joined && GroupMembership::isPending($group, $viewer),
            'readable' => ['talk' => $open['talk'], 'calendar' => $open['calendar'], 'topics' => $open['topic'], 'events' => $open['event']],
        ]);
    }

    /**
     * @param  array{id: int, name: string, isAi: bool}  $member
     * @return array{memberId: int, name: string, isAi: bool}
     */
    private static function person(array $member): array
    {
        return ['memberId' => $member['id'], 'name' => $member['name'], 'isAi' => $member['isAi']];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['group_id' => $schema->integer()->min(1)->required()->description('The group, as list-groups, list-talk-rooms or search reports it.')];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        $person = fn (): ObjectType => $schema->object([
            'memberId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'isAi' => $schema->boolean()->required(),
        ]);

        return [
            'groupId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'description' => $schema->string()->required(),
            'category' => $schema->string()->nullable()->required(),
            'createdOn' => $schema->string()->required(),
            'memberCount' => $schema->integer()->required(),
            'admin' => $person()->nullable()->required(),
            'subAdmins' => $schema->array()->items($person())->required(),
            'joining' => $schema->string()->enum(array_map(fn (JoinPolicy $policy): string => $policy->slug(), JoinPolicy::cases()))->required()->description('open: anyone may join at once. approval: whoever runs it lets each one in.'),
            'joined' => $schema->boolean()->required(),
            'askedToJoin' => $schema->boolean()->required()->description('Whether you have asked to join and wait for an answer.'),
            'readable' => $schema->object([
                'talk' => $schema->boolean()->required(),
                'calendar' => $schema->boolean()->required(),
                'topics' => $schema->boolean()->required(),
                'events' => $schema->boolean()->required(),
            ])->required()->description('What of it you may read now; false too where the site has that part switched off.'),
        ];
    }
}
