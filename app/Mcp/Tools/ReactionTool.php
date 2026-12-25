<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\DiaryAccess;
use App\Features\Diary\DiaryReactionSurface;
use App\Features\Group\BoardReactionSurface;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionSurface;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Features\Timeline\TimelineAccess;
use App\Features\Timeline\TimelineReactionSurface;
use App\Mcp\PostKind;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Every surface but talk, which has tools of its own. The gate of each kind is its reaction controller's,
 * and as there the emoji is validated after it, so an invalid one cannot tell a post that exists from one
 * that does not.
 */
abstract class ReactionTool extends PostKindTool
{
    public function features(): array
    {
        return [Feature::Reactions];
    }

    protected function kinds(): array
    {
        return [
            PostKind::Diary, PostKind::DiaryComment, PostKind::TimelinePost,
            PostKind::Topic, PostKind::TopicComment, PostKind::Event, PostKind::EventComment,
        ];
    }

    /**
     * @param  callable(Member, Model, string, ReactionSurface): bool  $write
     * @param  array<int, mixed>  $emojiRules
     */
    protected function react(Request $request, ReactionAggregates $reactions, callable $write, array $emojiRules): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        [$kind, $id] = $this->named($request);

        $post = self::reactable($member, $kind, $id);
        if ($post === null) {
            return $this->refused();
        }

        $emoji = (string) Validator::make(['emoji' => $request->get('emoji')], ['emoji' => $emojiRules])->validate()['emoji'];

        try {
            $write($member, $post, $emoji, match ($kind->feature()) {
                Feature::Diary => new DiaryReactionSurface,
                Feature::Timeline => new TimelineReactionSurface,
                default => new BoardReactionSurface,
            });
        } catch (ReactionRefused) {
            // Gone between the read above and the write's own lock.
            return $this->refused();
        }

        return Response::structured([
            'postType' => $kind->value,
            'postId' => $id,
            'reactions' => McpReactionSerializer::chips($reactions->of($member, $post)),
        ]);
    }

    private static function reactable(Member $member, PostKind $kind, int $id): ?Model
    {
        $diary = fn (?Diary $diary): bool => $diary !== null && DiaryAccess::canView($member, $diary);
        $topic = fn (?GroupTopic $topic): bool => $topic?->group !== null && GroupTopicAccess::canComment($topic, $member);
        $event = fn (?GroupEvent $event): bool => $event?->group !== null && GroupEventAccess::canComment($event, $member);

        [$post, $allowed] = match ($kind) {
            PostKind::Diary => [$post = Diary::find($id), $diary($post)],
            PostKind::DiaryComment => [$post = DiaryComment::find($id), $diary($post?->diary)],
            PostKind::TimelinePost => [$post = TimelinePost::find($id), $post !== null && TimelineAccess::canViewThread($member, $post)],
            PostKind::Topic => [$post = GroupTopic::find($id), $topic($post)],
            PostKind::TopicComment => [$post = GroupTopicComment::find($id), $topic($post?->topic)],
            PostKind::Event => [$post = GroupEvent::find($id), $event($post)],
            PostKind::EventComment => [$post = GroupEventComment::find($id), $event($post?->event)],
            PostKind::TalkMessage => [null, false],
        };

        return $allowed ? $post : null;
    }

    /**
     * @return array<string, Type>
     */
    protected function arguments(JsonSchema $schema, array $kinds): array
    {
        return [...parent::arguments($schema, $kinds), 'emoji' => $this->emojiSchema($schema)];
    }

    abstract protected function emojiSchema(JsonSchema $schema): Type;

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'postType' => $schema->string()->required(),
            'postId' => $schema->integer()->required(),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
        ];
    }
}
