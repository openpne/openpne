<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\Queries\ShowEvent;
use App\Features\GroupEvent\Serializers\McpGroupEventSerializer;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Mcp\Card\CardNote;
use App\Mcp\Card\PostCard;
use App\Models\GroupEventComment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-event')]
#[Title('Read an event')]
#[Description('One group event — when and where it is held, its deadline and capacity, its whole body as plain text, who takes part, who waits for a place, and one page of its comments, oldest first. While hasMoreComments is true, read on by handing lastEventCommentId back as after_event_comment_id. set-event-participation joins or cancels, where you have it.')]
#[IsReadOnly]
#[RendersApp(PostCard::class)]
class ReadEventTool extends GroupEventTool
{
    public function handle(Request $request, ShowEvent $show, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
            'after_event_comment_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $member = $this->member($request);
        $event = $show((int) $validated['event_id']);
        if ($event === null || ! GroupEventAccess::canViewEvent($event, $member)) {
            return $this->refused();
        }

        $after = isset($validated['after_event_comment_id']) ? (int) $validated['after_event_comment_id'] : null;
        $rows = $event->comments()
            ->with(['member', 'pictureSticker.file'])
            ->withCount(['pictures', 'nonPictures'])
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit(GroupEventCommentThread::SIZE + 1)
            ->get();
        $comments = $rows->take(GroupEventCommentThread::SIZE);

        return Response::structured(['event' => McpGroupEventSerializer::detail(
            $event,
            $event->participants()->orderBy('group_event_members.id')->limit(McpGroupEventSerializer::MAX_PARTICIPANTS)->get(),
            $comments,
            $rows->count() > GroupEventCommentThread::SIZE,
            $after,
            $member,
            $reactions->of($member, $event),
            $reactions($member, GroupEventComment::class, $comments->modelKeys()),
        )])->withMeta(CardNote::forEvent($member, $event));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Comments per page' => GroupEventCommentThread::SIZE,
            'Names in participants and in waitingMembers, the count being exact' => McpGroupEventSerializer::MAX_PARTICIPANTS,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()
                ->description('The event to read, as list-events reports it in eventId.'),
            'after_event_comment_id' => $schema->integer()->min(0)
                ->description('The lastEventCommentId of an earlier answer for this event, to read the comments after it; omit to start at the first.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['event' => McpGroupEventSerializer::detailSchema($schema)->required()];
    }
}
