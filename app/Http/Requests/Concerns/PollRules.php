<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Features\Polls\PollDraft;
use App\Rules\FourDigitYear;
use App\Support\BodyFormat;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** Shared by every form a poll can be made in. */
final class PollRules
{
    /**
     * Call before validation, after the form's own normalizing. A post written with no words has the
     * question for its body, so what quotes a body (search, mails, a list's line) needs no case for a poll.
     */
    public static function prepare(FormRequest $request): void
    {
        $poll = $request->input('poll');
        if (! is_array($poll)) {
            return;
        }

        $poll = self::trimmed($poll);
        $request->merge(['poll' => $poll]);

        $body = $request->input('body');
        if (is_string($poll['question']) && ($body === null || (is_string($body) && mb_trim($body) === ''))) {
            // As it was typed: read as Markdown, a question may lose its asterisks.
            $request->merge(['body' => $poll['question'], ...($request->has('format') ? ['format' => BodyFormat::Plain->value] : [])]);
        }
    }

    /**
     * @param  array<string, mixed>  $poll
     * @return array<string, mixed>
     */
    public static function trimmed(array $poll): array
    {
        $trim = static fn (mixed $value): mixed => is_string($value) ? mb_trim($value) : $value;
        $poll['question'] = $trim($poll['question'] ?? null);
        if (is_array($poll['options'] ?? null)) {
            $poll['options'] = array_values(array_filter(array_map($trim, $poll['options']), static fn (mixed $label): bool => $label !== '' && $label !== null));
        }

        return $poll;
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        if (! Feature::Polls->enabled()) {
            return ['poll' => ['nullable', static fn (string $attribute, mixed $value, Closure $fail) => $fail(__('This site has stopped taking polls. Take the poll off to post.'))]];
        }

        return [
            'poll' => ['nullable', 'array:question,options,multiple,names,closes_at'],
            'poll.question' => ['required_with:poll', 'string', 'max:'.PollDraft::MAX_QUESTION],
            'poll.options' => ['required_with:poll', 'array', 'min:'.PollDraft::MIN_OPTIONS, 'max:'.PollDraft::MAX_OPTIONS],
            'poll.options.*' => ['string', 'max:'.PollDraft::MAX_LABEL, 'distinct:strict'],
            'poll.multiple' => ['boolean'],
            'poll.names' => ['boolean'],
            // The last day is left out, being the year 10000 in a timezone further east.
            'poll.closes_at' => ['bail', 'nullable', 'date', new FourDigitYear, 'before:9999-12-31', static function (string $attribute, mixed $value, Closure $fail): void {
                // `after:now` would put the rule's own word "now" before the reader.
                if (! CarbonImmutable::parse($value)->isFuture()) {
                    $fail(__('Choose a time that is still to come.'));
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return [
            'poll' => __('Poll'),
            'poll.question' => __('Question'),
            'poll.options' => __('Choices'),
            'poll.options.*' => __('Choice'),
            'poll.closes_at' => __('Poll deadline'),
        ];
    }

    /** @param  array<string, mixed>  $validated */
    public static function draft(array $validated): ?PollDraft
    {
        $poll = $validated['poll'] ?? null;

        return $poll === null ? null : new PollDraft(
            question: $poll['question'],
            options: array_values($poll['options']),
            multiple: (bool) ($poll['multiple'] ?? false),
            showsNames: (bool) ($poll['names'] ?? true),
            closesAt: isset($poll['closes_at']) ? CarbonImmutable::parse($poll['closes_at'])->setTimezone(config('app.timezone')) : null,
        );
    }
}
