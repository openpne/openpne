<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Features\Polls\PollInput;
use App\Support\BodyFormat;
use Illuminate\Foundation\Http\FormRequest;

/** What a form does with a poll that came with it, before {@see PollInput} is asked. */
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

        $poll = PollInput::trimmed($poll);
        $request->merge(['poll' => $poll]);

        $body = $request->input('body');
        if (is_string($poll['question']) && ($body === null || (is_string($body) && mb_trim($body) === ''))) {
            // As it was typed: read as Markdown, a question may lose its asterisks.
            $request->merge(['body' => $poll['question'], ...($request->has('format') ? ['format' => BodyFormat::Plain->value] : [])]);
        }
    }
}
