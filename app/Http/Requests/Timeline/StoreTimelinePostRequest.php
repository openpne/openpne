<?php

namespace App\Http\Requests\Timeline;

use App\Features\Polls\PollDraft;
use App\Features\Polls\PollInput;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Features\Timeline\TimelineBody;
use App\Features\Timeline\TimelineVisibility;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Concerns\PostImageRules;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTimelinePostRequest extends FormRequest
{
    /**
     * Where each inline compose form returns to, keyed by its return_to token. An allowlist,
     * never the Referer: a Referer-derived redirect is attacker-influenced, and the token also
     * pins "back" to page 1, where the fresh post actually is.
     */
    private const RETURN_ROUTES = [
        'index' => 'timeline.index',
        'friend' => 'timeline.friend',
        'home' => 'home',
    ];

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => TimelineBody::normalize($this->input('body'))]);
        }

        PollRules::prepare($this);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => TimelineBody::rules(),
            'visibility' => ['required', TimelineVisibility::rule()],
            'image' => PostImageRules::singleUpload(),
            'return_to' => ['nullable', Rule::in(array_keys(self::RETURN_ROUTES))],
            ...MentionRules::rules(TimelineBody::MAX),
            ...PollInput::rules(),
        ];
    }

    /** The route the posting page returns to on success, or null for the standalone form. */
    public function returnRoute(): ?string
    {
        $token = $this->validated()['return_to'] ?? null;

        return $token === null ? null : self::returnRouteOf($token);
    }

    private static function returnRouteOf(string $token): ?string
    {
        // The page may have been open when the unit that owns it was switched off.
        if ($token === 'friend' && ! Feature::Friend->enabled()) {
            return 'timeline.index';
        }

        return self::RETURN_ROUTES[$token] ?? null;
    }

    /**
     * Validation failures land back on the form deterministically — the inline form's page via
     * its token, the standalone compose page otherwise — instead of the Referer-driven default.
     */
    protected function getRedirectUrl(): string
    {
        // input() may hold an array (return_to[]=…); a non-string token is simply not allowlisted.
        $token = $this->input('return_to');
        $route = is_string($token) ? (self::returnRouteOf($token) ?? 'timeline.new') : 'timeline.new';

        return route($route);
    }

    public function toData(): TimelinePostFormData
    {
        $validated = $this->validated();

        return new TimelinePostFormData(
            body: $validated['body'],
            visibility: Visibility::from($validated['visibility']),
            mentions: MentionRules::normalize($validated['mentions'] ?? []),
        );
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return PollInput::labels();
    }

    public function pollDraft(): ?PollDraft
    {
        return PollInput::draft($this->validated());
    }
}
