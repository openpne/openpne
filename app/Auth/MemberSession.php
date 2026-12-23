<?php

declare(strict_types=1);

namespace App\Auth;

/** One sign-in of a member, as its stored session describes it (docs/internals/sessions.md, "The device list"). */
final readonly class MemberSession
{
    /**
     * @param  string  $key  names this sign-in to the member's own browser; never the session id
     * @param  int|null  $signedInAt  null for a sign-in made before the stamp existed
     * @param  string|null  $browser  the known browser it was made from; null for one not recorded
     */
    public function __construct(
        public string $key,
        public ?int $signedInAt,
        public int $lastActiveAt,
        public ?string $ip,
        public ?string $userAgent,
        public ?string $browser = null,
    ) {}
}
