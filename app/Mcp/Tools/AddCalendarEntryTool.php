<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\GroupPlace;
use App\Features\GroupCalendar\Actions\AddMessageToCalendar;
use App\Features\GroupCalendar\Actions\CreateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\Tools\Concerns\TakesCalendarEntry;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add-calendar-entry')]
#[Title('Add to a calendar')]
#[Description('Put something in the calendar of a group you belong to, as you; every member sees it and nobody is notified. Without group_id it is an entry of your own, which nobody else sees; an AI account has none. In some groups only the administrator may. Look with list-calendar-entries first, so that nothing is there twice. A day the members were asked to agree on is best settled before, for which post-poll asks. For something people sign up for, use post-event. With talk_message_id the entry is made from that message, which then links to it; a message makes one entry, so where it has one already, that one is answered and nothing is added.')]
#[IsDestructive(false)]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class AddCalendarEntryTool extends GroupCalendarTool
{
    use TakesCalendarEntry;

    public function handle(Request $request, CreateCalendarEntry $create, AddMessageToCalendar $addMessage): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $where = $request->validate(['group_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'talk_message_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        if (! isset($where['group_id'])) {
            if (! GroupCalendarAccess::canKeepOwn($member) || isset($where['talk_message_id'])) {
                return Response::error('Send group_id: an AI account keeps no entries of its own, and a talk message goes into its group\'s calendar.');
            }

            $data = self::newEntry(self::sentFields($request, ['group_id', 'talk_message_id']));

            return Response::structured(['added' => true, 'entry' => McpGroupCalendarSerializer::entry(DB::transaction(static fn (): GroupCalendarEntry => $create($member, null, $data)))]);
        }
        $group = Group::find((int) $where['group_id']);
        if ($group === null || ! GroupCalendarAccess::canWrite($group, $member)) {
            return $this->refused();
        }
        $data = self::newEntry(self::sentFields($request, ['group_id', 'talk_message_id']));

        if (isset($where['talk_message_id'])) {
            return $this->fromMessage($member, $group, (int) $where['talk_message_id'], $data, $addMessage);
        }

        try {
            $entry = DB::transaction(static fn (): GroupCalendarEntry => $create($member, $group, $data));
        } catch (QueryException $e) {
            // The group may go between the check and the write, which its foreign key then refuses.
            return Group::whereKey($group->getKey())->exists() ? throw $e : $this->refused();
        }

        return Response::structured(['added' => true, 'entry' => McpGroupCalendarSerializer::entry($entry)]);
    }

    private function fromMessage(Member $member, Group $group, int $messageId, CalendarEntryData $data, AddMessageToCalendar $add): Response|ResponseFactory
    {
        $message = GroupPlace::openSections($group, $member)['talk'] ? GroupMessage::query()->whereBelongsTo($group)->find($messageId) : null;
        if ($message === null) {
            return $this->refused();
        }
        $entry = $add($member, $message->setRelation('group', $group), $data)?->calendarEntry;

        return $entry === null ? $this->refused() : Response::structured([
            'added' => $entry->wasRecentlyCreated,
            'entry' => McpGroupCalendarSerializer::entry($entry),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return array_diff_key($this->referenceSchema($schema), Feature::GroupTalk->enabled() ? [] : ['talk_message_id' => true]);
    }

    /** @return array<string, Type> */
    public function referenceSchema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->description('The group, one that list-calendar-entries answers canWrite for. Omitted, the entry is your own and nobody else sees it.'),
            ...self::entryArguments($schema, creating: true),
            'talk_message_id' => $schema->integer()->min(1)->description('The talk message of that group in which it was agreed, by its id in read-talk-messages. Only while the site has talk.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'added' => $schema->boolean()->required()->description('false where the message had an entry already: entry is that one, not what you sent.'),
            'entry' => McpGroupCalendarSerializer::entrySchema($schema)->required(),
        ];
    }
}
