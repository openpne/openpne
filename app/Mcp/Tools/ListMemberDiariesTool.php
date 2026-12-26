<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\ArchivePeriod;
use App\Features\Diary\Queries\ListFriendDiaries;
use App\Features\Diary\Queries\MemberDiaryStream;
use App\Features\Diary\Serializers\McpDiarySerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MemberBudget;
use App\Support\SearchInputRejected;
use App\Support\Stream\StreamCursor;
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

/** The member's page of diaries and the friends' feed. A tool of its own, as list-diaries is held by grants from before the friends' tier was listed anywhere. */
#[Name('list-member-diaries')]
#[Title('List one member\'s diaries')]
#[Description('The diaries of one member that you may read, the newest first, and with no member_id your own, private ones too. month narrows them to one month and keyword to those with every word of it in the title or the text. With friends=true, the newest of all your friends in one list instead. Unlike list-diaries and search, this includes what was posted for friends only. Read one whole with read-diary.')]
#[IsReadOnly]
#[Spends(MemberBudget::Search)]
#[AsMember]
class ListMemberDiariesTool extends DiaryTool
{
    protected const REFUSED = 'No such member, or a cursor that does not read.';

    public function handle(Request $request, MemberDiaryStream $diaries, ListFriendDiaries $ofFriends): Response|ResponseFactory
    {
        $validated = $request->validate([
            'member_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibited_if_accepted:friends'],
            'month' => ['sometimes', 'nullable', 'string', 'regex:/^[12]\d{3}-(0[1-9]|1[0-2])$/', 'prohibited_if_accepted:friends'],
            'keyword' => ['sometimes', 'nullable', 'string', 'prohibited_if_accepted:friends'],
            'friends' => ['sometimes', 'nullable', 'boolean'],
            'before' => ['sometimes', 'nullable', 'string'],
        ], ['month.regex' => 'The month is written YYYY-MM.']);
        $viewer = $this->member($request);

        $friends = (bool) ($validated['friends'] ?? false);
        if ($friends && ! Feature::Friend->enabled()) {
            return Response::error('This site has no friends: it has that part switched off.');
        }
        $owner = isset($validated['member_id']) ? Member::query()->find((int) $validated['member_id']) : $viewer;
        $before = null;
        if (isset($validated['before'])) {
            // Refused rather than read as the head, which would hand the same page out forever.
            $before = StreamCursor::tryParse($validated['before']);
            if ($before === null || ! is_int($before->id)) {
                return $this->refused();
            }
        }
        if ($owner === null || Gate::forUser($viewer)->denies('access', $owner)) {
            return $this->refused();
        }

        if (($throttled = $this->overBudget($viewer, MemberBudget::Search)) !== null) {
            return $throttled;
        }

        if ($friends) {
            $page = $ofFriends($viewer, $before);
            $page->rows->loadCount('nonPictures');
        } else {
            // The rules let a blank by, and some clients send one for what they leave out.
            $month = Str::trim((string) ($validated['month'] ?? ''));
            $period = $month === '' ? null : ArchivePeriod::fromYearMonthDay(...array_map(intval(...), explode('-', $month)));
            try {
                $page = $diaries($viewer, $owner, $before, $period, (string) self::text($request, 'keyword'));
            } catch (SearchInputRejected $e) {
                return Response::error($e->getMessage());
            }
        }

        return Response::structured([
            'diaries' => $page->rows->map(McpDiarySerializer::summary(...))->values()->all(),
            'hasOlder' => $page->hasOlder,
            'olderCursor' => $page->olderCursor()?->__toString(),
        ]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Diaries per page' => MemberDiaryStream::PER_PAGE, 'Diaries per page, with friends' => ListFriendDiaries::PER_PAGE];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        $arguments = $this->referenceSchema($schema);
        if (! Feature::Friend->enabled()) {
            unset($arguments['friends']);
        }

        return $arguments;
    }

    /** @return array<string, Type> */
    public function referenceSchema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)->description('Whose diaries, as list-members reports it in memberId; omit for your own.'),
            'month' => $schema->string()->description('One month as YYYY-MM, on the site\'s clock.'),
            'keyword' => $schema->string()->description('One or more words, separated by spaces.'),
            'friends' => $schema->boolean()->default(false)->description('true for the diaries of all your friends, your own left out. Goes with before alone.'),
            'before' => $schema->string()->description('The olderCursor of an earlier answer with the same arguments, to read on from there.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'diaries' => $schema->array()->items(McpDiarySerializer::summarySchema($schema))->required(),
            'hasOlder' => $schema->boolean()->required(),
            'olderCursor' => $schema->string()->nullable()->required(),
        ];
    }
}
