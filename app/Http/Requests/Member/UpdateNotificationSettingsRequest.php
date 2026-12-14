<?php

namespace App\Http\Requests\Member;

use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A partial map (`settings[{kind}][{channel}] = bool`): each surface posts a subset of the same shape.
 * Fail-closed: the `array:` key allowlists refuse any kind without a sender and any channel the kind does
 * not offer.
 */
class UpdateNotificationSettingsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $wired = implode(',', array_map(
            static fn (NotificationKind $kind): string => $kind->value,
            NotificationKind::wiredCases(),
        ));

        $rules = [
            'settings' => ['required', 'array:'.$wired],
            'settings.*' => ['array:web,mail'],
            'settings.*.*' => ['required', 'boolean'],
        ];

        foreach (NotificationKind::wiredCases() as $kind) {
            $channels = $kind->definition()->channels;
            if (count($channels) < count(NotificationChannel::cases())) {
                $rules['settings.'.$kind->value] = ['array:'.implode(',', array_map(
                    static fn (NotificationChannel $channel): string => $channel->value,
                    $channels,
                ))];
            }
        }

        return $rules;
    }
}
