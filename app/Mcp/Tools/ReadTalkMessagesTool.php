<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\ReplyReferences;
use App\Features\GroupTalk\Serializers\McpTalkSerializer;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Models\GroupMessage;
use App\Rules\FourDigitYear;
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

#[Name('read-talk-messages')]
#[Title('Read talk messages')]
#[Description('One page of a group\'s talk, oldest message first: the newest page, unless mode says otherwise. For what was said around a message that search or a notification named, send its message_id; for a day, send day. Reactions, polls with their results and editedAt come with each message; a cursor does not bring changes of them, so read the page again for those.')]
#[IsReadOnly]
class ReadTalkMessagesTool extends TalkTool
{
    private const MODES = ['latest', 'before', 'after', 'around'];

    public function handle(Request $request, GroupTalkMessages $messages, ReplyReferences $replies, ReactionAggregates $reactions): Response|ResponseFactory
    {
        // Clients fill in what they have no use for with an empty string.
        $day = $request->get('day') === '' ? null : $request->get('day');
        $request->merge(['day' => $day]);
        $validated = $request->validate([
            'group_id' => ['required', 'integer', 'min:1'],
            'mode' => ['sometimes', 'string', 'in:'.implode(',', self::MODES)],
            'cursor' => ['nullable', 'string', 'required_if:mode,before', 'required_if:mode,after'],
            'message_id' => ['nullable', 'integer', 'min:1', Rule::requiredIf($request->get('mode') === 'around' && $day === null), 'prohibited_if:mode,latest,before,after'],
            'day' => ['bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:'.CalendarWindow::FIRST_DAY, 'before_or_equal:'.CalendarWindow::LAST_DAY, 'prohibited_if:mode,latest,before,after', 'prohibits:message_id'],
        ]);

        $member = $this->member($request);
        $group = $this->readableRoom($member, (int) $validated['group_id']);
        if ($group === null) {
            return $this->refused();
        }

        $mode = $validated['mode'] ?? (isset($validated['message_id']) || isset($validated['day']) ? 'around' : 'latest');
        $middle = match (true) {
            $mode !== 'around' => null,
            isset($validated['day']) => $messages->firstFrom($group, $validated['day']),
            default => GroupMessage::query()->where('group_id', $group->getKey())->find((int) $validated['message_id']),
        };
        if ($mode === 'around' && $middle === null) {
            if (! isset($validated['day'])) {
                return $this->refused();
            }
            // Nothing has been said here yet, on that day or any other.
            $mode = 'latest';
        }
        // A cursor the server did not hand out is refused rather than read as "no cursor" the way the
        // web surface reads one.
        $cursor = match ($mode) {
            'latest' => null,
            'around' => GroupTalkCursor::of($middle),
            default => GroupTalkCursor::tryParse($validated['cursor'] ?? null),
        };
        if ($mode !== 'latest' && $cursor === null) {
            return $this->refused();
        }

        $page = match ($mode) {
            'before' => $messages->before($group, $cursor),
            'after' => $messages->after($group, $cursor),
            'around' => $messages->around($group, $cursor),
            default => $messages->latest($group),
        };

        $chips = $reactions($member, GroupMessage::class, $page->messages->map(fn (GroupMessage $message): int => (int) $message->getKey())->values()->all());

        // No relations asked for: this wire reports the answered author as an id, which is a column of
        // the parent row.
        return Response::structured(McpTalkSerializer::page($page, $group->members()->count(), $replies($group, $page->messages, with: []), $member, $chips, GroupTodoAccess::canUse($group, $member)));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Messages per page' => GroupTalkMessages::PER_PAGE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()
                ->description('The room to read, as list-talk-rooms reports it in groupId, or list-groups for one you have not joined.'),
            'mode' => $schema->string()->enum(self::MODES)->default('latest')
                ->description('latest: the newest page. before: older than cursor. after: newer than cursor. around: about message_id or day.'),
            'cursor' => $schema->string()
                ->description('previousCursor of an earlier page for mode=before, nextCursor for mode=after.'),
            'message_id' => $schema->integer()->min(1)->description('A message of this room to open the talk at. Leave mode out.'),
            'day' => $schema->string()->description('A day to open the talk at, as YYYY-MM-DD: its first message, or the next one after it. Leave mode out.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpTalkSerializer::pageSchema($schema);
    }
}
