<?php

declare(strict_types=1);

namespace App\Features\Member\Serializers;

use App\Auth\MemberSession;
use App\Auth\MemberSessions;
use App\Models\Member;
use App\Support\UserAgentLabel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;

class MemberDeviceSerializer
{
    /**
     * The device in use first; `devices` is null where the session driver cannot list them.
     *
     * @return array{devices: list<array{key: string, name: string|null, ip: string|null, current: bool, signedInAt: string|null, lastActiveAt: string}>|null}
     */
    public static function state(Member $member, Session $session): array
    {
        if (! MemberSessions::listable()) {
            return ['devices' => null];
        }

        $current = MemberSessions::currentKey($session);
        $devices = array_map(fn (MemberSession $device): array => [
            'key' => $device->key,
            'name' => UserAgentLabel::for($device->userAgent),
            'ip' => $device->ip,
            'current' => $device->key === $current,
            'signedInAt' => $device->signedInAt === null ? null : self::instant($device->signedInAt),
            'lastActiveAt' => self::instant($device->lastActiveAt),
        ], MemberSessions::of($member));

        return ['devices' => [
            ...array_filter($devices, fn (array $device): bool => $device['current']),
            ...array_filter($devices, fn (array $device): bool => ! $device['current']),
        ]];
    }

    private static function instant(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, config('app.timezone'))->toIso8601String();
    }
}
