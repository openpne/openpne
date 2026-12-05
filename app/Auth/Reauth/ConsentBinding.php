<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Mcp\OAuth\ConsentRequests;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;

/** `$token` is the consent screen's `auth_token`, carried with the check (docs/internals/mcp.md, "Signing in from a client"). */
final class ConsentBinding implements GrantBinding
{
    public function __construct(private readonly Session $session, private readonly ?string $request, private readonly ?string $token) {}

    public function check(Member $locked): void
    {
        $row = ConsentRequests::matching($this->session, $locked, $this->request, $this->token);
        if ($row === null || ! ConsentRequests::isOpen($row)) {
            throw new ReauthStale;
        }
    }

    public function bind(Member $locked): string
    {
        return (string) $this->request;
    }

    public function payload(): array
    {
        return [];
    }

    public function committed(Session $session): void {}
}
