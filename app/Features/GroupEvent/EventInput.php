<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Data\SlotData;
use App\Models\GroupEvent;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;

/** What an event takes besides its pictures and its poll. The form and the AI tools both read it here. */
final class EventInput
{
    /** @return array<string, list<mixed>> */
    public static function rules(bool $creating): array
    {
        return [
            'name' => ['required', 'string', MaxBytes::ofText()],
            'body' => ['required', 'string', MaxBytes::ofText()],
            'area' => ['string', MaxBytes::ofText()],
            // On create, OpenPNE 3 requires the open date to be today or later. An edit keeps one that is over.
            'open_date' => ['required', 'date_format:Y-m-d', ...($creating ? ['after_or_equal:today'] : [])],
            'open_time' => ['nullable', 'date_format:H:i'],
            'open_date_comment' => ['string', MaxBytes::ofText()],
            // Date-only (no time): OpenPNE 3's form is a date widget, and isClosed/isExpired add a
            // whole day, so a time component would shift the join window.
            'application_deadline' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            // The column's own ceiling.
            'capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'accepts_waiting' => ['sometimes', 'nullable', 'boolean'],
            ...EventSlots::rules(),
            'format' => ['sometimes', 'string', BodyFormat::authorable()],
        ];
    }

    /**
     * The stock message would put the rule's own word "today" before the reader.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'open_date.after_or_equal' => __('Choose today or a later date.'),
            'application_deadline.after_or_equal' => __('Choose today or a later date.'),
        ];
    }

    /** @return array<string, string> */
    public static function labels(): array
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
        ];
    }

    /**
     * OpenPNE 3 validateApplicationDeadline: a deadline, if set, must be on or before the open date.
     *
     * @param  string  $date  Y-m-d, as the rules let it through
     * @return string|null what is wrong with it
     */
    public static function lateDeadline(string $date, ?string $deadline): ?string
    {
        return $deadline !== null && $deadline > $date ? __('The application deadline must be on or before the open date.') : null;
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid): GroupEventFormData
    {
        return new GroupEventFormData(
            name: $valid['name'],
            body: $valid['body'],
            open_date: $valid['open_date'],
            open_date_comment: $valid['open_date_comment'] ?? '',
            area: $valid['area'] ?? '',
            application_deadline: $valid['application_deadline'] ?? null,
            capacity: isset($valid['capacity']) ? (int) $valid['capacity'] : null,
            format: BodyFormat::tryFrom($valid['format'] ?? ''),
            open_time: array_key_exists('open_time', $valid) ? (string) $valid['open_time'] : null,
            slots: array_key_exists('slots', $valid) ? SlotData::listOf($valid['slots'] ?? []) : null,
            accepts_waiting: isset($valid['accepts_waiting']) ? (bool) $valid['accepts_waiting'] : null,
        );
    }

    /**
     * The event as it is now, with what was sent put over it. The time, the slots and the waiting list are left to the
     * Action where they were not sent, which keeps them.
     *
     * @param  array<string, mixed>  $valid  what the rules let through
     */
    public static function over(GroupEvent $now, array $valid): GroupEventFormData
    {
        return self::data([
            'name' => $now->name,
            'body' => $now->body,
            'open_date' => $now->open_date->format('Y-m-d'),
            'open_date_comment' => (string) $now->open_date_comment,
            'area' => (string) $now->area,
            'application_deadline' => $now->application_deadline?->format('Y-m-d'),
            'capacity' => $now->capacity,
            ...$valid,
        ]);
    }
}
