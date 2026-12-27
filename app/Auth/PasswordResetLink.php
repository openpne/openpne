<?php

namespace App\Auth;

use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * A reset link read before the transaction and spent inside it, so the hash comparison never runs
 * under SQLite's write lock. The broker checks the lifetime before the reset reaches this.
 */
final readonly class PasswordResetLink implements PasswordAuthority
{
    private function __construct(private string $tokenHash) {}

    /** @throws PasswordResetLinkUnusable */
    public static function read(Member $member, #[SensitiveParameter] string $token): self
    {
        $hash = DB::table(self::table())->where('email', $member->getEmailForPasswordReset())->value('token');
        if ($hash === null || ! Hash::check($token, $hash)) {
            throw new PasswordResetLinkUnusable;
        }

        return new self($hash);
    }

    /**
     * @param  Member  $locked  the row read FOR UPDATE: an address changed meanwhile finds no link
     *
     * @throws PasswordResetLinkUnusable
     */
    public function spend(Member $locked): void
    {
        $spent = DB::table(self::table())
            ->where('email', $locked->getEmailForPasswordReset())
            ->where('token', $this->tokenHash)
            ->delete();
        if ($spent !== 1) {
            throw new PasswordResetLinkUnusable;
        }
    }

    private static function table(): string
    {
        return config('auth.passwords.'.config('fortify.passwords').'.table');
    }
}
