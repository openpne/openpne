<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Post\Actions\CreateComment;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Features\Timeline\TimelineBody;
use App\Features\Timeline\TimelinePosting;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\PostKind;
use App\Models\Member;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Rules\MaxBytes;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-comment')]
#[Title('Comment on a topic, an event or a timeline post')]
#[Description('Add a comment to a topic or an event of a group you belong to, or a reply to a timeline post, as you. The author is notified, and so may be those who have already commented. A comment on a topic or an event cannot be edited afterwards. On an event it does not say that you will take part. For a diary, use post-diary-comment.'.self::ONLY_AS_SHOWN)]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class PostCommentTool extends PostKindTool
{
    protected function kinds(): array
    {
        return [PostKind::TimelinePost, PostKind::Topic, PostKind::Event];
    }

    protected function offers(PostKind $kind): bool
    {
        return parent::offers($kind) && ($kind !== PostKind::TimelinePost || TimelinePosting::enabled());
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);
        [$kind, $id] = $this->named($request);

        $body = self::text($request, 'body');
        $timeline = $kind === PostKind::TimelinePost;
        $body = Validator::make(
            // Before the cap is measured, as the reply form's request does.
            ['body' => $timeline && is_string($body) ? TimelineBody::normalize($body) : $body],
            ['body' => $timeline ? TimelineBody::rules() : ['required', 'string', MaxBytes::ofText()]],
        )->validate()['body'];

        $comment = $timeline ? self::reply($member, $id, $body) : self::comment($member, $kind, $id, $body);

        return $comment === null ? $this->refused() : Response::structured(['comment' => [
            'postType' => match ($kind) {
                PostKind::Topic => PostKind::TopicComment->value,
                PostKind::Event => PostKind::EventComment->value,
                default => $kind->value,
            },
            'postId' => (int) $comment->getKey(),
            'body' => $comment->body,
            'createdAt' => $comment->created_at->toIso8601String(),
        ]]);
    }

    private static function reply(Member $member, int $id, string $body): ?TimelinePost
    {
        // Answers with the first post of the thread, so a reply to a reply joins the same thread.
        $root = app(ShowTimelinePost::class)($member, $id);

        try {
            return $root === null ? null : app(CreateReply::class)($member, $root, $body);
        } catch (ModelNotFoundException) {
            // Gone between the read above and the write's own lock.
            return null;
        }
    }

    private static function comment(Member $member, PostKind $kind, int $id, string $body): ?Post
    {
        $post = $kind->stored()->model()::find($id);

        try {
            return $post === null ? null : app(CreateComment::class)($member, $post, $body);
        } catch (PostActionException|ModelNotFoundException) {
            return null;
        }
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Bytes in the body, on a topic or an event' => MaxBytes::TEXT_COLUMN, 'Characters in the body, on a timeline post' => TimelineBody::MAX];
    }

    /**
     * @return array<string, Type>
     */
    protected function arguments(JsonSchema $schema, array $kinds): array
    {
        return [...parent::arguments($schema, $kinds), 'body' => $schema->string()->required()
            ->description('The comment, in plain text. On a timeline post at most '.TimelineBody::MAX.' characters; on a topic or an event at most '.MaxBytes::TEXT_COLUMN.' bytes.')];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['comment' => $schema->object([
            'postType' => $schema->string()->required()->description('What the comment itself is called by the tools that take a post_type.'),
            'postId' => $schema->integer()->required()->description('The id of the new comment, not of the post it is on.'),
            'body' => $schema->string()->required(),
            'createdAt' => $schema->string()->required(),
        ])->required()];
    }
}
