<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\Actions\DeleteCalendarEntry;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete-calendar-entry')]
#[Title('Delete a calendar entry')]
#[Description('Delete an entry of a group\'s calendar for everyone, whoever added it; one that repeats goes with all its days, for which skip-calendar-day takes out one. Nobody is notified and it cannot be undone, so do it only when a member has asked for it. The answer is the entry as it was, from which it can be added again.')]
#[IsDestructive]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class DeleteCalendarEntryTool extends GroupCalendarTool
{
    public function handle(Request $request, DeleteCalendarEntry $delete): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $entry = self::writable($member, self::entryId($request));
        if ($entry === null) {
            return $this->refused();
        }

        $was = McpGroupCalendarSerializer::entry($entry);
        $delete($member, $entry);

        return Response::structured(['deleted' => $was]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->required()->description('The entry, as list-calendar-entries reports it in entryId.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['deleted' => McpGroupCalendarSerializer::entrySchema($schema)->required()->description('What it was.')];
    }
}
