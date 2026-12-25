<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Actions\CreateComment;
use App\Features\Diary\Queries\ShowDiary;
use App\Features\DirectMessage\Actions\SendDirectMessage;
use App\Features\DirectMessage\DirectMessageAccess;
use App\Features\DirectMessage\Exceptions\DirectMessageActionException;
use App\Features\DirectMessage\Queries\ChatReplyLineage;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Stickers\PictureSticker;
use App\Features\Stickers\StickerKind;
use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;
use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Features\Timeline\TimelinePosting;
use App\Http\Requests\Concerns\MentionRules;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Writes;
use App\Mcp\StickerPlace;
use App\Mcp\Tools\Concerns\ChecksWhoMayBeWrittenTo;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\MemberBudget;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** @phpstan-type Sent DiaryComment|TimelinePost|GroupTopicComment|GroupEventComment|GroupMessage|DirectMessage */
#[Name('send-sticker')]
#[Title('Send a sticker')]
#[Description('Send one sticker as you: as a comment on a diary, a topic, an event or a timeline post, or as a message in a group talk or to a member. It is either a picture from list-stickers (picture_id) or a few words of your own drawn large (words and look). It counts as an ordinary comment or message, so the same people are notified. On an event it does not say that you will take part.')]
#[Writes]
#[AsMember]
class SendStickerTool extends McpTool
{
    use ChecksWhoMayBeWrittenTo;

    protected const REFUSED = 'No such place — or it is not yours to write in.';

    public function features(): array
    {
        return [Feature::Stickers];
    }

    public function anyOfFeatures(): array
    {
        return array_map(fn (StickerPlace $place): Feature => $place->feature(), StickerPlace::cases());
    }

    /** Which of the two is known only once the place is. */
    public function budgets(): array
    {
        return [MemberBudget::Posting, MemberBudget::DirectMessage];
    }

    protected function hasSomethingToOffer(): bool
    {
        return self::offered() !== [];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $words = self::text($request, 'words');
        // Before the line breaks are looked for, as the screens' requests do.
        $words = is_string($words) ? MentionRules::normalizeNewlines($words) : $words;
        $validated = Validator::make([
            ...$request->only(['to', 'to_id', 'picture_id', 'look']),
            ...($words === null ? [] : ['words' => $words]),
        ], [
            'to' => ['required', 'string', Rule::in(self::values(self::offered()))],
            'to_id' => ['required', 'integer', 'min:1'],
            'picture_id' => ['sometimes', 'integer', 'min:1', 'prohibits:words,look'],
            'words' => ['required_without:picture_id', 'string'],
            'look' => ['required_with:words', 'string'],
        ])->validate();

        $place = StickerPlace::from($validated['to']);

        $budget = $place === StickerPlace::DirectMessage ? MemberBudget::DirectMessage : MemberBudget::Posting;
        if (($throttled = $this->overBudget($member, $budget)) !== null) {
            return $throttled;
        }

        // Asked only behind each place's own gate, so a refusal tells an outsider nothing of a group's pictures.
        $sticker = fn (?Group $group): StickerLook|Sticker => isset($validated['picture_id'])
            ? self::picture((int) $validated['picture_id'], $group)
            : self::look($validated['words'], $validated['look']);
        $body = fn (StickerLook|Sticker $picked): string => $picked instanceof Sticker ? $picked->name : $validated['words'];

        try {
            $sent = self::send($member, $place, (int) $validated['to_id'], $sticker, $body);
        } catch (GroupTopicActionException|GroupEventActionException|GroupTalkActionException|DirectMessageActionException|ModelNotFoundException) {
            // Gone, or closed to the member, between the gate and the write's own check.
            return $this->refused();
        }

        return $sent === null ? $this->refused() : Response::structured(['sent' => [
            'postType' => $place->sentAs()?->value,
            'id' => (int) $sent->getKey(),
            'body' => $sent->body,
            'sticker' => StickerKind::of($sent)?->value,
            'createdAt' => $sent->created_at->toIso8601String(),
        ]]);
    }

    /**
     * @param  Closure(?Group): (StickerLook|Sticker)  $sticker
     * @param  Closure(StickerLook|Sticker): string  $body
     * @return Sent|null null where the member may not write
     */
    private static function send(Member $member, StickerPlace $place, int $id, Closure $sticker, Closure $body): DiaryComment|TimelinePost|GroupTopicComment|GroupEventComment|GroupMessage|DirectMessage|null
    {
        switch ($place) {
            case StickerPlace::Diary:
                $diary = app(ShowDiary::class)($member, $id);
                if ($diary === null) {
                    return null;
                }
                $picked = $sticker(null);

                return app(CreateComment::class)($member, $diary, $body($picked), sticker: $picked);

            case StickerPlace::TimelinePost:
                $root = app(ShowTimelinePost::class)($member, $id);
                if ($root === null) {
                    return null;
                }
                $picked = $sticker(null);

                return app(CreateReply::class)($member, $root, $body($picked), sticker: $picked);

            case StickerPlace::Topic:
                $topic = GroupTopic::find($id);
                if ($topic?->group === null || ! GroupTopicAccess::canComment($topic, $member)) {
                    return null;
                }
                $picked = $sticker($topic->group);

                return app(CreateTopicComment::class)($member, $topic, $body($picked), sticker: $picked);

            case StickerPlace::Event:
                $event = GroupEvent::find($id);
                if ($event?->group === null || ! GroupEventAccess::canComment($event, $member)) {
                    return null;
                }
                $picked = $sticker($event->group);

                return app(CreateEventComment::class)($member, $event, $body($picked), sticker: $picked);

            case StickerPlace::TalkRoom:
                $group = Group::find($id);
                if ($group === null || ! GroupTalkAccess::canPost($group, $member)) {
                    return null;
                }
                $picked = $sticker($group);

                return app(CreateGroupMessage::class)($member, $group, $body($picked), sticker: $picked);

            case StickerPlace::DirectMessage:
                $recipient = self::counterpart($member, $id);
                if ($recipient === null || ! DirectMessageAccess::canSend($member, $recipient) || ! self::mayWrite($member, $recipient)) {
                    return null;
                }
                $picked = $sticker(null);

                return app(SendDirectMessage::class)($member, app(ChatReplyLineage::class)($member, $recipient, $body($picked), $picked), asDraft: false);
        }
    }

    /**
     * The screens send the words plain where the look cannot be used. A caller that asked for a sticker is told instead.
     *
     * @throws ValidationException
     */
    private static function look(string $words, string $look): StickerLook
    {
        if (! WordSticker::fits($words)) {
            throw ValidationException::withMessages(['words' => ['The words of a sticker are one line of at most '.WordSticker::MAX_LENGTH.' characters.']]);
        }

        return WordSticker::lookFor($words, $look, false) ?? throw self::unusable('look');
    }

    /**
     * The refusal of PictureSticker tells its reader to reload a page.
     *
     * @throws ValidationException
     */
    private static function picture(int $id, ?Group $group): Sticker
    {
        try {
            $picture = PictureSticker::picked('picture:'.$id, $group, false);
        } catch (ValidationException) {
            $picture = null;
        }

        return $picture ?? throw self::unusable('picture_id');
    }

    private static function unusable(string $argument): ValidationException
    {
        return ValidationException::withMessages([$argument => ['This is not one that list-stickers gives for that place.']]);
    }

    /** @return list<StickerPlace> */
    private static function offered(): array
    {
        return array_values(array_filter(StickerPlace::cases(), fn (StickerPlace $place): bool => $place->feature()->enabled() && match ($place) {
            StickerPlace::TimelinePost => TimelinePosting::enabled(),
            StickerPlace::DirectMessage => self::tokenReachesMessages(),
            default => true,
        }));
    }

    /**
     * @param  list<StickerPlace>  $places
     * @return list<string>
     */
    private static function values(array $places): array
    {
        return array_map(fn (StickerPlace $place): string => $place->value, $places);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Characters in the words' => WordSticker::MAX_LENGTH];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return self::arguments($schema, self::offered());
    }

    /**
     * @return array<string, Type>
     */
    public function referenceSchema(JsonSchema $schema): array
    {
        return self::arguments($schema, StickerPlace::cases());
    }

    /**
     * @param  list<StickerPlace>  $places
     * @return array<string, Type>
     */
    private static function arguments(JsonSchema $schema, array $places): array
    {
        $to = $schema->string()->required()->description('Where to send it: under a post, in a group\'s talk, or to a member.');
        $sources = array_map(fn (StickerPlace $place): string => $place->value.': '.$place->idSource(), $places);

        return [
            'to' => $places === [] ? $to : $to->enum(self::values($places)),
            'to_id' => $schema->integer()->min(1)->required()->description('Which one, by the id the reading tools give. '.implode('; ', $sources).'.'),
            'picture_id' => $schema->integer()->min(1)->description('A picture from list-stickers. Not together with words.'),
            'words' => $schema->string()->max(WordSticker::MAX_LENGTH)->description('Without picture_id: the words, one line of at most '.WordSticker::MAX_LENGTH.' characters.'),
            'look' => $schema->string()->description('Goes with words: one of the looks list-stickers gives.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['sent' => $schema->object([
            'postType' => $schema->string()->nullable()->required()->description('What the sticker is called by the tools that take a post_type; null for a direct message.'),
            'id' => $schema->integer()->required(),
            'body' => $schema->string()->required()->description('The words, or the name of the picture.'),
            'sticker' => StickerKind::schema($schema)->required(),
            'createdAt' => $schema->string()->required(),
        ])->required()];
    }
}
