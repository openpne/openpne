<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;
use Illuminate\Contracts\Session\Session;

/** What a check makes for the save to spend its grant on (docs/internals/security.md, "Grants"). */
interface GrantBinding
{
    /**
     * Under the issuing transaction's member lock, before the proof is verified, so a refusal spends no code.
     *
     * @throws ReauthStale
     */
    public function check(Member $locked): void;

    /** After the proof is verified, in the same transaction; returns the grant's subject. */
    public function bind(Member $locked): string;

    /** @return array<string, mixed> */
    public function payload(): array;

    public function committed(Session $session): void;
}
