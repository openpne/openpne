<?php

namespace App\Http\Requests\GroupEvent;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\EventInput;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Files\CopiedUpload;
use App\Files\PostImages;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventImage;
use App\Models\Member;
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
            ...EventInput::rules($this->creates()),
            // What is made from an event migrated from OpenPNE 3 may keep its format. The form names the event, so the
            // body keeps it when that one has gone since.
            ...($this->has('copy_of') ? ['format' => ['sometimes', 'string', Rule::in([...BodyFormat::AUTHORABLE, BodyFormat::Op3->value])]] : []),
            // The event this one is made from, and the attachments of it that the form still showed.
            'copy_of' => ['sometimes', 'integer'],
            'copy_images' => ['sometimes', 'array'],
            'copy_images.*' => ['integer'],
            ...PostImageRules::rules(),
            ...PollInput::rules(),
        ];
    }

    protected function creates(): bool
    {
        return true;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Classic keeps OpenPNE 3's form, which asks for a place; Modern's posts by Inertia.
            if (! $this->hasHeader('X-Inertia') && $this->input('area') === '') {
                $validator->errors()->add('area', __('validation.required', ['attribute' => __('Area')]));
            }
            $late = $validator->errors()->hasAny(['open_date', 'application_deadline']) ? null : EventInput::lateDeadline($this->input('open_date'), $this->input('application_deadline'));
            if ($late !== null) {
                $validator->errors()->add('application_deadline', $late);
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
        return EventInput::data($this->validated());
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return EventInput::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...EventInput::labels(),
            ...PostImageRules::attributes(),
            ...PollInput::labels(),
        ];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
