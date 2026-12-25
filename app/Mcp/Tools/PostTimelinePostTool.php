<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Features\Timeline\TimelinePosting;
use App\Features\Timeline\TimelineVisibility;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Timeline\StoreReplyRequest;
use App\Http\Requests\Timeline\StoreTimelinePostRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\SpendsMemberBudget;
use App\Support\Visibility;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-timeline-post')]
#[Title('Post on the timeline')]
#[Description('Write a new post on the timeline, as you. Mind the audience: a post for all members, the default, reaches the notifications of the whole site, and one for friends those of your friends. An @name in it is only text and mentions nobody. To answer a post, use post-comment.')]
#[Writes]
#[AsMember]
class PostTimelinePostTool extends TimelineTool
{
    use SpendsMemberBudget;

    public function handle(Request $request, CreateTimelinePost $create): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }
        if (($throttled = $this->overBudget($member, 'posting', 'mcp-posting', 'posts and changes')) !== null) {
            return $throttled;
        }

        self::refuseImages($request);

        // The switch is no secret, and the caller may read the timeline all the same.
        if (! TimelinePosting::enabled()) {
            return Response::error('This site takes no new posts on the timeline.');
        }

        $offered = self::offeredBySlug();
        $body = self::text($request, 'body');

        /** @var array{body: string, visibility?: string} $validated */
        $validated = Validator::make(
            // Before the cap is measured, as the compose form's request does.
            ['body' => is_string($body) ? MentionRules::normalizeNewlines($body) : $body, ...$request->only(['visibility'])],
            ['body' => (new StoreTimelinePostRequest)->rules()['body'], 'visibility' => ['sometimes', 'required', 'string', Rule::in(array_keys($offered))]],
        )->validate();

        $post = $create($member, new TimelinePostFormData($validated['body'], $offered[$validated['visibility'] ?? Visibility::Members->slug()]));

        return Response::structured(['post' => [
            'timelinePostId' => (int) $post->getKey(),
            'body' => $post->body,
            'visibility' => $post->visibility->slug(),
            'createdAt' => $post->created_at->toIso8601String(),
        ]]);
    }

    /**
     * Without the web-public tier: opening a post to people outside the site stays a choice made on its screen.
     *
     * @return array<string, Visibility>
     */
    private static function offeredBySlug(): array
    {
        $offered = [];

        foreach (TimelineVisibility::options() as $tier) {
            if ($tier !== Visibility::Open) {
                $offered[$tier->slug()] = $tier;
            }
        }

        return $offered;
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Characters in the body' => StoreReplyRequest::BODY_MAX];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->fields($schema, array_keys(self::offeredBySlug()));
    }

    /**
     * @return array<string, Type>
     */
    public function referenceSchema(JsonSchema $schema): array
    {
        return $this->fields($schema, [Visibility::Members->slug(), Visibility::Friends->slug(), Visibility::Private->slug()]);
    }

    /**
     * @param  list<string>  $audiences
     * @return array<string, Type>
     */
    private function fields(JsonSchema $schema, array $audiences): array
    {
        return [
            'body' => $schema->string()->required()->max(StoreReplyRequest::BODY_MAX)
                ->description('The post. Plain text; line breaks are kept, and a #tag becomes a link.'),
            'visibility' => $schema->string()->enum($audiences)->default(Visibility::Members->slug())
                ->description('Who may read it. members: everyone signed in. friends: your friends. private: only you. It cannot be changed afterwards.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['post' => $schema->object([
            'timelinePostId' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'visibility' => $schema->string()->required(),
            'createdAt' => $schema->string()->required(),
        ])->required()];
    }
}
