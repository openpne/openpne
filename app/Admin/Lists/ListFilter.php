<?php

declare(strict_types=1);

namespace App\Admin\Lists;

use Closure;
use Illuminate\Database\Eloquent\Builder;

final class ListFilter
{
    /**
     * @param  array<string, string>|null  $options  label by value; null takes any value, and only from a link
     * @param  Closure(Builder<*>, string): mixed  $apply
     */
    private function __construct(
        public readonly string $name,
        private readonly string $label,
        private readonly ?array $options,
        private readonly Closure $apply,
    ) {}

    /** @param  Closure(Builder<*>, bool): mixed  $apply */
    public static function yesNo(string $name, string $label, Closure $apply): self
    {
        return new self($name, $label, ['1' => __('Yes'), '0' => __('No')], fn (Builder $query, string $value): mixed => $apply($query, $value === '1'));
    }

    /**
     * @param  array<int|string, string>  $options  label by value
     * @param  Closure(Builder<*>, string): mixed  $apply
     */
    public static function choice(string $name, string $label, array $options, Closure $apply): self
    {
        return new self($name, $label, $options, $apply);
    }

    /** @param  Closure(Builder<*>, string): mixed  $apply */
    public static function fromLink(string $name, string $label, Closure $apply): self
    {
        return new self($name, $label, null, $apply);
    }

    /** @param  Builder<*>  $query */
    public function applyTo(Builder $query, string $value): bool
    {
        if ($value === '' || ($this->options !== null && ! array_key_exists($value, $this->options))) {
            return false;
        }
        ($this->apply)($query, $value);

        return true;
    }

    /** @return array<string, mixed> */
    public function toProps(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'options' => $this->options === null ? null : array_map(
                static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label],
                array_keys($this->options),
                $this->options,
            ),
        ];
    }
}
