<?php

declare(strict_types=1);

namespace App\Http\Requests\Post;

use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Features\Post\PostAccess;
use App\Features\Post\PostKind;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Http\Requests\Concerns\SendsSticker;
use App\Models\Post;
use App\Rules\MaxBytes;
use Illuminate\Foundation\Http\FormRequest;

class StoreCommentRequest extends FormRequest
{
    use SendsSticker;

    private ?Post $post = null;

    /** Before validation, so that who may not comment and a post that is not there get the same 404 whatever they send. */
    public function authorize(): bool
    {
        abort_unless(PostAccess::canAnswer($this->user(), $this->commented()), 404);

        return true;
    }

    public function commented(): ?Post
    {
        $kind = PostKind::from($this->route('kind'))->parent();

        return $this->post ??= $kind->model()::find($this->route($kind->page()[1]));
    }

    /**
     * OpenPNE 3 right-trims the comment body (opValidatorString rtrim) before validating, so a
     * whitespace-only comment is rejected as empty rather than stored blank.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => rtrim($this->input('body'))]);
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', MaxBytes::ofText()],
            ...PostImageRules::rules(),
            ...PollInput::rules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...PostImageRules::attributes(), ...PollInput::labels()];
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
