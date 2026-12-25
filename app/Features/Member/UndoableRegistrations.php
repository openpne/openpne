<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Models\Member;
use App\Models\SecondFactorUndo;
use App\Models\Vendor\Passkey;
use App\Support\UserAgentLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use SensitiveParameter;

/** See docs/internals/security.md, "Taking back a registration". */
final class UndoableRegistrations
{
    /** Call in the transaction that registered it, with the member's row locked. Null stands for the authenticator app. */
    public static function record(Member $locked, ?Passkey $passkey): SecondFactorUndoLink
    {
        $raw = Str::random(40);
        SecondFactorUndo::create([
            'member_id' => $locked->getKey(),
            'token_hash' => SecondFactorUndo::hash($raw),
            'passkey_id' => $passkey?->getKey(),
            'mfa_setup_version' => $passkey === null ? (int) $locked->mfa_setup_version : null,
            'device' => UserAgentLabel::for(request()->userAgent()),
            'created_at' => now(),
        ]);

        return new SecondFactorUndoLink($raw, $locked->email);
    }

    public static function find(#[SensitiveParameter] string $rawToken): ?SecondFactorUndo
    {
        return SecondFactorUndo::where('token_hash', SecondFactorUndo::hash($rawToken))->first();
    }

    /**
     * What the link takes back: the factors registered with it or after it that the member still holds, oldest first.
     *
     * @return Collection<int, UndoableRegistration>
     */
    public static function from(SecondFactorUndo $undo, Member $member): Collection
    {
        if ($undo->isExpired() || $member->withdrawal_started_at !== null) {
            return collect();
        }

        return self::held($member, SecondFactorUndo::where('member_id', $member->getKey())->where('id', '>=', $undo->id)->oldest('id')->get());
    }

    /**
     * What the link leaves, though a link of its own could still take it back.
     *
     * @return Collection<int, UndoableRegistration>
     */
    public static function before(SecondFactorUndo $undo, Member $member): Collection
    {
        return self::held($member, SecondFactorUndo::where('member_id', $member->getKey())->where('id', '<', $undo->id)->oldest('id')->get()
            ->reject(fn (SecondFactorUndo $record): bool => $record->isExpired()));
    }

    /**
     * @param  Collection<int, SecondFactorUndo>  $records
     * @return Collection<int, UndoableRegistration>
     */
    private static function held(Member $member, Collection $records): Collection
    {
        $passkeys = $member->passkeys()->whereKey($records->pluck('passkey_id')->filter()->all())->get()->keyBy(fn (Passkey $passkey) => $passkey->getKey());
        $appVersion = $member->hasEnabledTwoFactorAuthentication() ? (int) $member->mfa_setup_version : null;

        return $records
            ->filter(fn (SecondFactorUndo $record): bool => $record->passkey_id !== null
                ? $passkeys->has($record->passkey_id)
                : $record->mfa_setup_version === $appVersion)
            ->map(fn (SecondFactorUndo $record): UndoableRegistration => new UndoableRegistration($record, $passkeys->get($record->passkey_id)))
            ->values();
    }

    /** Once the member's address is another one, the mailbox the links went to no longer speaks for them. Call with the row locked. */
    public static function forget(Member $locked): void
    {
        self::delete(SecondFactorUndo::where('member_id', $locked->getKey())->pluck('id')->all());
    }

    /** Call with the member's row locked. */
    public static function forgetFrom(SecondFactorUndo $undo): void
    {
        self::delete(SecondFactorUndo::where('member_id', $undo->member_id)->where('id', '>=', $undo->id)->pluck('id')->all());
    }

    /**
     * By id, since a delete by member would lock the index gap beside another member's rows on InnoDB.
     *
     * @param  array<int, mixed>  $ids
     */
    private static function delete(array $ids): void
    {
        if ($ids !== []) {
            SecondFactorUndo::whereKey($ids)->delete();
        }
    }
}
