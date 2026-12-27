<?php

namespace App\Http\Requests\GroupTalk;

use App\Features\GroupTalk\TalkBody;
use App\Features\Polls\PollDraft;
use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\GroupMessageSend;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreGroupMessageRequest extends FormRequest
{
    private const LATE_SECONDS = 300;

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if ($body === null) {
            // ConvertEmptyStringsToNull has turned the composer's empty field into null; back to a
            // string so `body === ''` is the one shape "no words" takes and the write always receives a string.
            $this->merge(['body' => '']);
        } elseif (is_string($body)) {
            // Before the length check, so a CRLF body is not measured a line-break longer than the
            // one the member typed — and so a stored body's newlines match the offsets mentions will
            // carry.
            $this->merge(['body' => TalkBody::normalize($body)]);
        }
        // Anything else is left exactly as it came, for the `string` rule to refuse: coercing it
        // here would let an attachment carry a body of the wrong type past validation.

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The body may be empty when something is attached on either wire; `required_without_all`
            // is implicit, so `nullable` does not stop it being asked.
            'body' => ['nullable', 'string', 'max:'.TalkBody::MAX, 'required_without_all:images,image'],
            ...PostImageRules::rules(),
            ...PollRules::rules(),
            // A talk tab open across a deploy still sends the lone `image` wire, and ignoring it would
            // 201 the body and silently drop the file.
            'image' => ['prohibits:images', ...PostImageRules::single()],
            // `sometimes` still validates a key holding null (what ConvertEmptyStringsToNull makes of an
            // empty field), so a present-but-empty value 422s and the composer omits the key when not replying.
            'reply_to_message_id' => ['sometimes', 'integer', 'min:1'],
            // docs/internals/group-talk.md, "Sent once".
            'send_key' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            // What a device that kept the message says of it (docs/internals/offline.md).
            'sender_id' => ['sometimes', 'integer'],
            'written_seconds_ago' => ['sometimes', 'integer', 'min:0'],
            ...MentionRules::rules(TalkBody::MAX),
        ];
    }

    /** The Classic form lands back on its conversation rather than wherever the Referer points. */
    protected function getRedirectUrl(): string
    {
        return route('group.talk.show', ['group' => $this->route('group')]);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...PostImageRules::attributes(), ...PollRules::attributes(), 'image' => __('Images')];
    }

    /**
     * The default names both upload fields to say the body is required — a sentence about the wire,
     * not about what the member has to do.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['body.required_without_all' => __('Enter a message or attach an image.')];
    }

    /**
     * The attachment set, whichever wire named it — `images[]`, or the legacy lone `image` from a
     * pre-deploy tab (see rules()).
     *
     * @return array<int, UploadedFile>
     */
    public function pickedImages(): array
    {
        $images = $this->file('images', []);
        $legacy = $this->file('image');

        return $images === [] && $legacy instanceof UploadedFile ? [$legacy] : $images;
    }

    /**
     * The picker's selection, not yet resolved against the body — that is the write's job
     * (App\Features\Timeline\Actions\ResolveMentions).
     *
     * @return list<array{member_id: int, offset: int, length: int}>
     */
    public function mentions(): array
    {
        return MentionRules::normalize($this->validated()['mentions'] ?? []);
    }

    /** The message being answered, as the composer named it; null when this answers nothing. */
    public function replyToMessageId(): ?int
    {
        $id = $this->validated()['reply_to_message_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /**
     * When it was written, for one that waited long enough for a reader to take it wrongly. The device tells an age and
     * not a time, as its clock may be off.
     */
    public function writtenAt(): ?CarbonImmutable
    {
        $ago = (int) $this->validated('written_seconds_ago', 0);

        return $ago < self::LATE_SECONDS || $ago > GroupMessageSend::KEPT_DAYS * 86400 ? null : CarbonImmutable::now()->subSeconds($ago);
    }

    /** Not a rule: words whose look cannot be used are still sent, as words ({@see WordSticker::lookFor}). */
    public function sticker(): ?StickerLook
    {
        return WordSticker::lookFor($this->validated('body'), $this->input('sticker'), $this->pickedImages() !== []);
    }

    public function pollDraft(): ?PollDraft
    {
        return PollRules::draft($this->validated());
    }
}
