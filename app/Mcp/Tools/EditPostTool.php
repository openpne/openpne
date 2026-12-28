<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\Diary\Exceptions\DiaryActionException;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\EventInput;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupTalk\Actions\UpdateGroupMessage;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\TalkBody;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\Timeline\Actions\UpdateTimelinePost;
use App\Features\Timeline\TimelineBody;
use App\Files\ImageEdit;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\KeptMentions;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Rules\MaxBytes;
use App\Support\LineBreaks;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-post')]
#[Title('Edit your own post')]
#[Description('Change the words of a diary, a timeline post or reply, a talk message, a topic or an event that you wrote. What you send takes the place of the whole title or body, so start from read-post-source: the body the other tools give has lost its formatting. Who may read it, its pictures and its poll stay, and nobody is notified. When and where an event is, edit-event changes. An @name you add is only text.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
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
                $post instanceof GroupEvent => self::event($member, $post, $words),
                $post instanceof TimelinePost => self::timelinePost($member, $post, $words),
                $post instanceof GroupMessage => self::talkMessage($member, $post, $words),
            };
        } catch (DiaryActionException|GroupTopicActionException|GroupEventActionException|GroupTalkActionException|ModelNotFoundException) {
            // Gone, or no longer the caller's to edit, between the read above and the write's own check.
            return $this->refused();
        }

        return Response::structured(['post' => self::source($kind, $edited)]);
    }

    /**
     * What was not sent is taken from the post under the lock, here and in the two below: the owner may be saving it on a page.
     *
     * @param  array<string, mixed>  $words
     */
    private static function diary(Member $member, Diary $diary, array $words): Diary
    {
        $words = Validator::make($words, [
            'title' => ['string', MaxBytes::ofText()],
            'body' => [Rule::requiredIf(! array_key_exists('title', $words)), 'string', 'filled', MaxBytes::ofText()],
        ])->validate();

        app(UpdateDiary::class)($member, $diary, fn (Diary $now): DiaryFormData => new DiaryFormData(
            title: $words['title'] ?? (string) $now->title,
            body: $words['body'] ?? $now->body,
            visibility: $now->visibility,
        ), ImageEdit::none());

        return $diary;
    }

    /** @param  array<string, mixed>  $words */
    private static function topic(Member $member, GroupTopic $topic, array $words): GroupTopic
    {
        $words = self::titled($words);

        return app(UpdateTopic::class)($member, $topic, fn (GroupTopic $now): GroupTopicFormData => new GroupTopicFormData(
            name: $words['title'] ?? $now->name,
            body: $words['body'] ?? $now->body,
        ), ImageEdit::none());
    }

    /** @param  array<string, mixed>  $words */
    private static function event(Member $member, GroupEvent $event, array $words): GroupEvent
    {
        $words = self::titled($words);
        if (array_key_exists('title', $words)) {
            $words['name'] = $words['title'];
        }

        return app(UpdateEvent::class)($member, $event, fn (GroupEvent $now): GroupEventFormData => EventInput::over($now, $words), ImageEdit::none());
    }

    /**
     * @param  array<string, mixed>  $words
     * @return array{title?: string, body?: string}
     */
    private static function titled(array $words): array
    {
        return Validator::make($words, [
            'title' => ['string', 'filled', MaxBytes::ofText()],
            'body' => [Rule::requiredIf(! array_key_exists('title', $words)), 'string', 'filled', MaxBytes::ofText()],
        ])->validate();
    }

    /** @param  array<string, mixed>  $words */
    private static function timelinePost(Member $member, TimelinePost $post, array $words): TimelinePost
    {
        $body = self::body($words, TimelineBody::rules());

        return app(UpdateTimelinePost::class)($member, $post, $body, KeptMentions::in($post, $body));
    }

    /** @param  array<string, mixed>  $words */
    private static function talkMessage(Member $member, GroupMessage $message, array $words): GroupMessage
    {
        // An attachment stands on its own, so its words may be taken away.
        $body = self::body($words, [$message->images()->doesntExist() ? 'required' : 'present', 'string', 'max:'.TalkBody::MAX]);

        return app(UpdateGroupMessage::class)($member, $message, $body, KeptMentions::in($message, $body));
    }

    /**
     * @param  array<string, mixed>  $words
     * @param  list<mixed>  $rules
     */
    private static function body(array $words, array $rules): string
    {
        if (is_string($words['body'] ?? null)) {
            // Before the cap is measured, as the edit form's request does.
            $words['body'] = LineBreaks::toLf($words['body']);
        }

        return Validator::make($words, ['title' => ['missing'], 'body' => $rules], ['title.missing' => 'This kind of post has no title.'])->validate()['body'];
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Bytes in the title' => MaxBytes::TEXT_COLUMN,
            'Bytes in the body, of a diary, a topic or an event' => MaxBytes::TEXT_COLUMN,
            'Characters in the body, of a timeline post' => TimelineBody::MAX,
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
                ->description('The new title, of a diary, a topic or an event only. Omit it to leave the title as it is.'),
            'body' => $schema->string()
                ->description('The new body, whole, in the format read-post-source reports. Omit it to change only the title.'),
        ];
    }
}
