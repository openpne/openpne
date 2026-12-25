<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\Diary\Exceptions\DiaryActionException;
use App\Features\GroupTalk\Actions\UpdateGroupMessage;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\TalkBody;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\Timeline\Actions\UpdateTimelinePost;
use App\Files\ImageEdit;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Timeline\StoreReplyRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Writes;
use App\Models\Diary;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Rules\MaxBytes;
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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-post')]
#[Title('Edit your own post')]
#[Description('Change the words of a diary, a timeline post or reply, a talk message or a topic that you wrote. What you send takes the place of the whole title or body, so start from read-post-source: the body the other tools give has lost its formatting. Who may read it, its pictures and its poll stay as they are, and nobody is notified. A member the body already mentions stays mentioned while that @name is still in it; an @name you add is only text.')]
#[IsIdempotent]
#[Writes]
#[AsMember]
class EditPostTool extends OwnPostTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);
        [$kind, $id] = $this->named($request);

        $post = self::editable($member, $kind, $id);
        if ($post === null) {
            return $this->refused();
        }

        $words = array_filter(['title' => self::text($request, 'title'), 'body' => self::text($request, 'body')], fn (mixed $value): bool => $value !== null);

        try {
            $edited = match (true) {
                $post instanceof Diary => self::diary($member, $post, $words),
                $post instanceof GroupTopic => self::topic($member, $post, $words),
                $post instanceof TimelinePost => self::timelinePost($member, $post, $words),
                $post instanceof GroupMessage => self::talkMessage($member, $post, $words),
            };
        } catch (DiaryActionException|GroupTopicActionException|GroupTalkActionException|ModelNotFoundException) {
            // Gone, or no longer the caller's to edit, between the read above and the write's own check.
            return $this->refused();
        }

        return Response::structured(['post' => self::source($kind, $edited)]);
    }

    /** @param  array<string, mixed>  $words */
    private static function diary(Member $member, Diary $diary, array $words): Diary
    {
        $words = Validator::make($words, [
            'title' => ['string', new MaxBytes(self::BODY_MAX_BYTES)],
            'body' => ['required_without:title', 'string', 'filled', new MaxBytes(self::BODY_MAX_BYTES)],
        ])->validate();

        app(UpdateDiary::class)($member, $diary, new DiaryFormData(
            title: $words['title'] ?? (string) $diary->title,
            body: $words['body'] ?? $diary->body,
            visibility: $diary->visibility,
        ), ImageEdit::none());

        return $diary;
    }

    /** @param  array<string, mixed>  $words */
    private static function topic(Member $member, GroupTopic $topic, array $words): GroupTopic
    {
        $words = Validator::make($words, [
            'title' => ['string', 'filled', new MaxBytes(self::BODY_MAX_BYTES)],
            'body' => ['required_without:title', 'string', 'filled', new MaxBytes(self::BODY_MAX_BYTES)],
        ])->validate();

        return app(UpdateTopic::class)($member, $topic, new GroupTopicFormData(
            name: $words['title'] ?? $topic->name,
            body: $words['body'] ?? $topic->body,
        ), ImageEdit::none());
    }

    /** @param  array<string, mixed>  $words */
    private static function timelinePost(Member $member, TimelinePost $post, array $words): TimelinePost
    {
        $body = self::body($words, (new StoreReplyRequest)->rules()['body']);

        return app(UpdateTimelinePost::class)($member, $post, $body, self::keptMentions($post, $body));
    }

    /** @param  array<string, mixed>  $words */
    private static function talkMessage(Member $member, GroupMessage $message, array $words): GroupMessage
    {
        // An attachment stands on its own, so its words may be taken away.
        $body = self::body($words, [$message->images()->doesntExist() ? 'required' : 'present', 'string', 'max:'.TalkBody::MAX]);

        return app(UpdateGroupMessage::class)($member, $message, $body, self::keptMentions($message, $body));
    }

    /**
     * @param  array<string, mixed>  $words
     * @param  list<mixed>  $rules
     */
    private static function body(array $words, array $rules): string
    {
        if (is_string($words['body'] ?? null)) {
            // Before the cap is measured, as the edit form's request does.
            $words['body'] = MentionRules::normalizeNewlines($words['body']);
        }

        return Validator::make($words, ['title' => ['missing'], 'body' => $rules], ['title.missing' => 'This kind of post has no title.'])->validate()['body'];
    }

    /**
     * The mentions the post holds, each where its text next stands in the new body: a caller cannot send them,
     * and an edit without them would take them all away.
     *
     * @return list<array{member_id: int, offset: int, length: int}>
     */
    private static function keptMentions(TimelinePost|GroupMessage $post, string $body): array
    {
        $kept = [];
        $from = 0;

        foreach ($post->mentions->sortBy('offset') as $mention) {
            $length = (int) $mention->length;
            $at = mb_strpos($body, mb_substr($post->body, (int) $mention->offset, $length), $from);

            if ($at !== false) {
                $kept[] = ['member_id' => (int) $mention->member_id, 'offset' => $at, 'length' => $length];
                $from = $at + $length;
            }
        }

        return $kept;
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Bytes in the title' => self::BODY_MAX_BYTES,
            'Bytes in the body, of a diary or a topic' => self::BODY_MAX_BYTES,
            'Characters in the body, of a timeline post' => StoreReplyRequest::BODY_MAX,
            'Characters in the body, of a talk message' => TalkBody::MAX,
        ];
    }

    /**
     * @return array<string, Type>
     */
    protected function arguments(JsonSchema $schema, array $kinds): array
    {
        return [
            ...parent::arguments($schema, $kinds),
            'title' => $schema->string()
                ->description('The new title, of a diary or a topic only. Omit it to leave the title as it is.'),
            'body' => $schema->string()
                ->description('The new body, whole, in the format read-post-source reports. Omit it to change only the title.'),
        ];
    }
}
