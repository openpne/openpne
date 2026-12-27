<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Timeline\Queries\HomeFeed;
use App\Features\Timeline\Queries\MemberTimeline;
use App\Features\Timeline\Queries\RowsPage;
use App\Features\Timeline\Queries\TagFeed;
use App\Features\Timeline\Queries\TimelineFeedAfter;
use App\Features\Timeline\Serializers\McpTimelineSerializer;
use App\Mcp\Attributes\AsMember;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\SettledFeed;
use App\Support\Stream\StreamCursor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-timeline-posts')]
#[Title('List timeline posts')]
#[Description('The timeline as you see it, the newest post first. With member_id, one member\'s posts; with tag, those carrying that hashtag. read-timeline-post has the replies, which are only counted here (replyCount). To follow what is posted from now on, hand afterTimelinePostId of an answer without member_id and tag back as after_timeline_post_id, again at once while hasNewer is true. '.SettledFeed::WAIT)]
#[IsReadOnly]
#[AsMember]
class ListTimelinePostsTool extends TimelineTool
{
    public function handle(Request $request, HomeFeed $home, MemberTimeline $timeline, TagFeed $tagged, TimelineFeedAfter $feed, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'member_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'prohibits:tag,after_timeline_post_id'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:100', 'prohibits:after_timeline_post_id'],
            'before' => ['sometimes', 'nullable', 'string'],
            'after_timeline_post_id' => ['sometimes', 'nullable', 'integer', 'min:0', 'prohibits:before'],
        ]);
        $member = $this->member($request);

        if (isset($validated['after_timeline_post_id'])) {
            $after = (int) $validated['after_timeline_post_id'];
            $page = $feed($member, $after);

            return Response::structured(McpTimelineSerializer::postsAfter($page, $after, $member, $reactions($member, TimelinePost::class, $page['rows']->modelKeys())));
        }

        $owner = null;
        if (isset($validated['member_id'])) {
            $owner = Member::find((int) $validated['member_id']);
            if ($owner === null || Gate::forUser($member)->denies('access', $owner)) {
                return $this->refused();
            }
        }

        $before = null;
        if (isset($validated['before'])) {
            // A cursor that cannot name a post is refused rather than read as the head, which would hand the same page out forever.
            $before = StreamCursor::tryParse($validated['before']);
            if ($before === null || ! is_int($before->id)) {
                return $this->refused();
            }
        }

        $tag = isset($validated['tag']) ? preg_replace('/^[#＃]/u', '', $validated['tag']) : null;
        // Taken before the page is read, so the query's own time does not shorten the wait.
        $cutoff = SettledFeed::cutoff(new TimelinePost);
        $page = match (true) {
            $owner !== null => $timeline($member, $owner, $before),
            $tag !== null => $tagged($member, $tag, $before),
            default => $home($member, $before),
        };

        return Response::structured(McpTimelineSerializer::posts(
            $page,
            $owner === null && $tag === null && $before === null ? SettledFeed::startAmong($page->rows, $cutoff) : null,
            $member,
            $reactions($member, TimelinePost::class, $page->rows->modelKeys()),
        ));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Posts per page' => RowsPage::DEFAULT,
            'Posts per answer, with after_timeline_post_id' => SettledFeed::SIZE,
            'Seconds a new post may be held back, with after_timeline_post_id' => SettledFeed::SETTLE_SECONDS,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)
                ->description('A member whose posts to list, as the other tools report it in authorId; not with tag.'),
            'tag' => $schema->string()->max(100)
                ->description('A hashtag, with or without its #.'),
            'before' => $schema->string()
                ->description('The olderCursor of an earlier answer with the same member_id or tag, to read the '.RowsPage::DEFAULT.' posts before it; omit for the newest.'),
            'after_timeline_post_id' => $schema->integer()->min(0)
                ->description('The afterTimelinePostId of your previous answer, not a timelinePostId; not with before, member_id or tag.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpTimelineSerializer::postsSchema($schema);
    }
}
