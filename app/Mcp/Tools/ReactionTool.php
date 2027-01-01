<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Post\PostAccess;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Mcp\PostKind;
use App\Models\Member;
use App\Models\Post;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Every surface but talk, which has tools of its own. The gate of each kind is the reaction controller's,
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
     * @param  callable(Member, Post, string): bool  $write
     * @param  array<int, mixed>  $emojiRules
     */
    protected function react(Request $request, ReactionAggregates $reactions, callable $write, array $emojiRules): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        [$kind, $id] = $this->named($request);

        $post = $kind->stored()->model()::find($id);
        if (! PostAccess::canAnswer($member, $post)) {
            return $this->refused();
        }

        $emoji = (string) Validator::make(['emoji' => $request->get('emoji')], ['emoji' => $emojiRules])->validate()['emoji'];

        try {
            $write($member, $post, $emoji);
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
