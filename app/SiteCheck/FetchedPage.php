<?php

declare(strict_types=1);

namespace App\SiteCheck;

final class FetchedPage
{
    /** @param ?int $status null when nothing answered */
    public function __construct(
        public readonly ?int $status,
        public readonly string $body,
        public readonly ?string $location = null,
        public readonly ?string $error = null,
        /** @var array{from: int, to: int}|null when the server's certificate begins and ends, where the transport told */
        public readonly ?array $certificate = null,
    ) {}

    public function failedWith(int ...$curl): bool
    {
        return $this->status === null && preg_match('/^cURL error (\d+)/', (string) $this->error, $number) === 1 && in_array((int) $number[1], $curl, true);
    }

    public function answered(string $token): bool
    {
        return $this->status === 200 && trim($this->body) === $token;
    }

    /** The transport's reason without libcurl's pointer to its error table. */
    public function reason(): string
    {
        return trim((string) preg_replace('/\s*\(see https?:[^)]*\).*$/s', '', (string) $this->error));
    }
}
