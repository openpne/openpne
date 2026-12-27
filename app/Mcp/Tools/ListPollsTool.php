<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Polls\PollListStatus;
use App\Features\Polls\Queries\ListPolls;
use App\Features\Polls\Queries\PollReader;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Models\Group;
use App\Models\Poll;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-polls')]
#[Title('List polls')]
#[Description('The polls you may read that still take answers, the last asked first, with their choices and counts, which you chose (mine), the deadline, and who asked it where: in the talk, topics and events of your groups, in diaries and on the timeline. status=ended gives results. What a poll is about often stands above it: read its place before you explain or answer it. read-poll says who chose what.')]
#[IsReadOnly]
#[AsMember]
#[Spends(MemberBudget::Search)]
class ListPollsTool extends PollTool
{
    protected const REFUSED = 'No such group — or it is not yours to read.';

    public function anyOfFeatures(): array
    {
        return [Feature::GroupTalk, Feature::GroupTopic, Feature::GroupEvent, Feature::Diary, Feature::Timeline];
    }

    public function handle(Request $request, ListPolls $polls, PollReader $reader): Response|ResponseFactory
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', Rule::enum(PollListStatus::class)],
            'unanswered' => ['sometimes', 'nullable', 'boolean'],
            'asked_by_me' => ['sometimes', 'nullable', 'boolean'],
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'before' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $member = $this->member($request);

        // The rules let a blank by, and some clients send one for what they leave out.
        $validated = array_filter($validated, filled(...));

        $group = null;
        if (isset($validated['group_id'])) {
            $group = Group::query()->find((int) $validated['group_id']);
            // One setting opens a group's talk and its boards alike.
            if ($group === null || ! Feature::Group->enabled() || ! GroupTalkAccess::canView($group, $member)) {
                return $this->refused();
            }
        }

        if (($throttled = $this->overBudget($member, MemberBudget::Search)) !== null) {
            return $throttled;
        }

        [$page, $hasOlder] = $polls(
            $member,
            PollListStatus::from($validated['status'] ?? PollListStatus::Open->value),
            $group,
            mine: (bool) ($validated['asked_by_me'] ?? false),
            unanswered: (bool) ($validated['unanswered'] ?? false),
            before: isset($validated['before']) ? (int) $validated['before'] : null,
        );

        $olderCursor = $hasOlder ? (int) $page->last()->getKey() : null;
        // A post may have been deleted since its poll was read.
        $page = $page->filter(static fn (Poll $poll): bool => $poll->pollable !== null);
        // Named first, so the votes of the page are counted together.
        $reader->add($page);

        return Response::structured([
            'polls' => $page->map(static fn (Poll $poll): array => McpPollSerializer::listed($poll, $member))->values()->all(),
            'hasOlder' => $hasOlder,
            'olderCursor' => $olderCursor,
        ]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Polls per page' => ListPolls::PER_PAGE];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(PollListStatus::cases(), 'value'))->default(PollListStatus::Open->value)
                ->description('open: still taking answers. ended: by the deadline or by who asked. all: both.'),
            'unanswered' => $schema->boolean()->default(false)->description('true to get only the polls you have not voted in.'),
            'asked_by_me' => $schema->boolean()->default(false)->description('true to get only the polls you asked.'),
            'group_id' => $schema->integer()->min(1)->description('Only this group\'s, by its groupId, joined or not; omit for all.'),
            'before' => $schema->integer()->min(1)->description('The olderCursor of an earlier answer with the same arguments, to read on from there.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'polls' => $schema->array()->items(McpPollSerializer::listedSchema($schema))->required(),
            'hasOlder' => $schema->boolean()->required(),
            'olderCursor' => $schema->integer()->nullable()->required(),
        ];
    }
}
