<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Queries\ShowDiary;
use App\Features\Diary\Serializers\McpDiarySerializer;
use App\Features\Post\Actions\CreateComment;
use App\Features\Post\Exceptions\PostActionException;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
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

#[Name('post-diary-comment')]
#[Title('Comment on a diary')]
#[Description('Add a comment to a diary you can read, as yourself. The entry\'s author is notified, as is everyone who has already commented on it. Comments cannot be edited afterwards.'.self::ONLY_AS_SHOWN)]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
class PostDiaryCommentTool extends DiaryTool
{
    public function handle(Request $request, ShowDiary $show, CreateComment $create): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);

        /** @var array{diary_id: int, body: string} $validated */
        $validated = Validator::make(
            [
                'diary_id' => $request->get('diary_id'),
                // Both ends, which is what TrimStrings and OpenPNE 3's own rtrim
                // (opValidatorString) together leave the web form storing.
                'body' => self::text($request, 'body'),
            ],
            [
                'diary_id' => ['required', 'integer', 'min:1'],
                'body' => ['required', 'string', MaxBytes::ofText()],
            ],
        )->validate();

        $diary = $show($member, (int) $validated['diary_id']);
        if ($diary === null) {
            return $this->refused();
        }

        try {
            $comment = $create($member, $diary, $validated['body']);
        } catch (PostActionException|ModelNotFoundException) {
            // Gone, or closed to the member, between the read above and the write's own check.
            return $this->refused();
        }
        $comment->setRelation('member', $member);

        return Response::structured(['comment' => McpDiarySerializer::comment($comment, $member, [])]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Bytes in the body' => MaxBytes::TEXT_COLUMN];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'diary_id' => $schema->integer()->min(1)->required()
                ->description('The diary to comment on, as list-diaries reports it in diaryId.'),
            'body' => $schema->string()->required()
                ->description('The comment, at most '.MaxBytes::TEXT_COLUMN.' bytes.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['comment' => McpDiarySerializer::commentSchema($schema)->required()];
    }
}
