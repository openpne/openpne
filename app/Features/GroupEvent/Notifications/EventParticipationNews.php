<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Notifications;

/** Who joined and who canceled, newest last. */
final readonly class EventParticipationNews
{
    /**
     * @param  list<int>  $joined
     * @param  list<int>  $canceled
     */
    private function __construct(public array $joined, public array $canceled) {}

    /** @param  array<string, mixed>  $data */
    public static function fromRow(array $data): self
    {
        return new self(self::ids($data['joined_ids'] ?? null), self::ids($data['canceled_ids'] ?? null));
    }

    /** @return array{joined_ids: list<int>, canceled_ids: list<int>} */
    public function toRow(): array
    {
        return ['joined_ids' => $this->joined, 'canceled_ids' => $this->canceled];
    }

    public function names(int $memberId): bool
    {
        return in_array($memberId, [...$this->joined, ...$this->canceled], true);
    }

    public function with(int $memberId, bool $joined): self
    {
        $others = $this->without($memberId);

        return $joined
            ? new self([...$others->joined, $memberId], $others->canceled)
            : new self($others->joined, [...$others->canceled, $memberId]);
    }

    public function without(int $memberId): self
    {
        $left = static fn (array $ids): array => array_values(array_diff($ids, [$memberId]));

        return new self($left($this->joined), $left($this->canceled));
    }

    public function isEmpty(): bool
    {
        return $this->joined === [] && $this->canceled === [];
    }

    /** The member the row's sentence and face are about. */
    public function newestId(): ?int
    {
        $ids = $this->joined !== [] ? $this->joined : $this->canceled;

        return $ids === [] ? null : $ids[array_key_last($ids)];
    }

    /** @return list<int> */
    private static function ids(mixed $ids): array
    {
        return is_array($ids) ? array_values(array_map(intval(...), $ids)) : [];
    }
}
