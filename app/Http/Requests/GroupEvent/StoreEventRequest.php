<?php

namespace App\Http\Requests\GroupEvent;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Data\SlotData;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Polls\PollDraft;
use App\Files\CopiedUpload;
use App\Files\PostImages;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventImage;
use App\Models\Member;
use App\Rules\MaxBytes;
use App\Rules\PostUpload;
use App\Support\BodyFormat;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Create an event. Posting authority is gated in authorize() — before validation runs — so an
 * unauthorized member's invalid payload gets the same 404 as a valid one and never leaks the
 * community's posting policy ("every refusal is 404").
 */
class StoreEventRequest extends FormRequest
{
    // Bytes, not characters, equal to the TEXT column MySQL enforces at insert, so no migrated value
    // is locked out of re-editing.
    private const BODY_MAX_BYTES = 65535;

    private ?GroupEvent $copySource = null;

    /** @var list<CopiedUpload>|null */
    private ?array $copies = null;

    public function authorize(): bool
    {
        $group = $this->route('group');
        $viewer = $this->user();
        if (! $group instanceof Group || ! $viewer instanceof Member
            || ! GroupEventAccess::canPostEvent($group, $viewer)) {
            abort(404);
        }

        return true;
    }

    /**
     * OpenPNE 3 right-trims string fields (opValidatorString rtrim), and stores '' rather than null for
     * an open_date_comment left out. An area left out is stored the same.
     */
    protected function prepareForValidation(): void
    {
        foreach (['name', 'body'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => rtrim($this->input($field))]);
            }
        }
        // A non-string is left untouched so the string rule refuses it rather than casting it to "Array".
        foreach (['open_date_comment', 'area'] as $field) {
            $text = $this->input($field);
            if ($text === null || is_string($text)) {
                $this->merge([$field => rtrim((string) $text)]);
            }
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
            'body' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
            'area' => ['string', new MaxBytes(self::BODY_MAX_BYTES)],
            'open_date' => $this->openDateRules(),
            'open_time' => ['nullable', 'date_format:H:i'],
            'open_date_comment' => ['string', new MaxBytes(self::BODY_MAX_BYTES)],
            // Date-only (no time): OpenPNE 3's form is a date widget, and isClosed/isExpired add a
            // whole day, so a time component would shift the join window.
            'application_deadline' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            // The column's own ceiling.
            'capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'accepts_waiting' => ['sometimes', 'nullable', 'boolean'],
            ...EventSlots::rules(),
            // op3 is never author-able: it exists only on bodies migrated from OpenPNE 3, and on what is
            // made from one. The form names it, so the body keeps it when that event has gone since.
            'format' => ['sometimes', Rule::in([
                BodyFormat::Plain->value,
                BodyFormat::Markdown->value,
                ...($this->has('copy_of') ? [BodyFormat::Op3->value] : []),
            ])],
            // The event this one is made from, and the attachments of it that the form still showed.
            'copy_of' => ['sometimes', 'integer'],
            'copy_images' => ['sometimes', 'array'],
            'copy_images.*' => ['integer'],
            ...PostImageRules::rules(),
            ...PollRules::rules(),
        ];
    }

    /** On create, OpenPNE 3 requires the open date to be today or later; editing lifts that. */
    protected function openDateRules(): array
    {
        return ['required', 'date_format:Y-m-d', 'after_or_equal:today'];
    }

    /** OpenPNE 3 validateApplicationDeadline: a deadline, if set, must be on or before the open date. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Classic keeps OpenPNE 3's form, which asks for a place; Modern's posts by Inertia.
            if (! $this->hasHeader('X-Inertia') && $this->input('area') === '') {
                $validator->errors()->add('area', __('validation.required', ['attribute' => __('Area')]));
            }
            $openDate = $this->input('open_date');
            $deadline = $this->input('application_deadline');
            if ($openDate && $deadline && ! $validator->errors()->hasAny(['open_date', 'application_deadline']) && strtotime($deadline) > strtotime($openDate)) {
                $validator->errors()->add('application_deadline', __('The application deadline must be on or before the open date.'));
            }
            if ($this->copiedImages()->count() + count((array) $this->file('images', [])) > PostImages::MAX_IMAGES) {
                $validator->errors()->add('images', __('An event can have at most :max attachments.', ['max' => PostImages::MAX_IMAGES]));

                return;
            }
            foreach ($this->copies() as $copy) {
                (new PostUpload)->validate('images', $copy, fn (string $message) => $validator->errors()->add('images', $message));
            }
        });
    }

    public function toData(): GroupEventFormData
    {
        $v = $this->validated();

        return new GroupEventFormData(
            name: $v['name'],
            body: $v['body'],
            open_date: $v['open_date'],
            open_date_comment: $v['open_date_comment'] ?? '',
            area: $v['area'] ?? '',
            application_deadline: $v['application_deadline'] ?? null,
            capacity: isset($v['capacity']) ? (int) $v['capacity'] : null,
            format: isset($v['format']) ? BodyFormat::from($v['format']) : null,
            open_time: array_key_exists('open_time', $v) ? (string) $v['open_time'] : null,
            slots: array_key_exists('slots', $v) ? SlotData::listOf($v['slots'] ?? []) : null,
            accepts_waiting: isset($v['accepts_waiting']) ? (bool) $v['accepts_waiting'] : null,
        );
    }

    /**
     * The attachments of the new event: those kept from the one it is made from, then the uploads.
     *
     * @return list<UploadedFile>
     */
    public function attachments(): array
    {
        return [...$this->copies(), ...array_values($this->file('images', []))];
    }

    /** @return list<CopiedUpload> */
    private function copies(): array
    {
        return $this->copies ??= $this->copiedImages()
            ->map(fn (GroupEventImage $image) => $image->file === null ? null : CopiedUpload::of($image->file))
            ->filter()->values()->all();
    }

    /**
     * Null also when the event has been deleted or hidden since the form was opened: what the member
     * wrote is then posted without its attachments.
     */
    private function copySource(): ?GroupEvent
    {
        $group = $this->route('group');

        return $this->copySource ??= $group instanceof Group
            ? GroupEventAccess::copySource($group, $this->user(), $this->input('copy_of'))
            : null;
    }

    /** @return Collection<int, GroupEventImage> */
    private function copiedImages(): Collection
    {
        $ids = array_filter((array) $this->input('copy_images', []), is_numeric(...));

        return $this->copySource()?->images->load('file')->whereIn('id', $ids)->values() ?? new Collection;
    }

    /**
     * The stock message would put the rule's own word "today" before the reader.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'open_date.after_or_equal' => __('Choose today or a later date.'),
            'application_deadline.after_or_equal' => __('Choose today or a later date.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => __('Title'),
            'body' => __('Body'),
            'open_date' => __('Open date'),
            'open_time' => __('Start time'),
            'open_date_comment' => __('Open date comment'),
            'area' => __('Area'),
            'application_deadline' => __('Application deadline'),
            'capacity' => __('Capacity'),
            'accepts_waiting' => __('Waiting list'),
            ...EventSlots::attributes(),
            ...PostImageRules::attributes(),
            ...PollRules::attributes(),
        ];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollRules::draft($this->validated());
    }
}
