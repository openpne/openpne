<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Models\GroupCalendarEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-calendar-entry')]
#[Title('Read a calendar entry')]
#[Description('One entry of a group\'s calendar, or of your own, with its whole note, who added it and who changed it last and, where it repeats, the next days it begins on and those taken out.')]
#[IsReadOnly]
#[AsMember]
class ReadCalendarEntryTool extends GroupCalendarTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $entry = GroupCalendarEntry::find(self::entryId($request));

        return $entry !== null && GroupCalendarAccess::canViewEntry($entry, $this->member($request))
            ? Response::structured(['entry' => McpGroupCalendarSerializer::entry($entry)])
            : $this->refused();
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
        return ['entry' => McpGroupCalendarSerializer::entrySchema($schema)->required()];
    }
}
