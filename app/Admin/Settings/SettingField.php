<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Support\SnsSettingKey;
use BackedEnum;

/** One setting on a {@see SettingsScreen}: how it is drawn, and what a save accepts for it. */
final class SettingField
{
    /**
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $props  what the control of this kind takes besides the label and the help
     */
    private function __construct(
        public readonly SnsSettingKey $key,
        private readonly string $kind,
        public readonly array $rules,
        private readonly array $props = [],
        private ?string $help = null,
    ) {}

    public static function toggle(SnsSettingKey $key): self
    {
        return new self($key, 'toggle', ['required', 'boolean']);
    }

    public static function number(SnsSettingKey $key, int $min, int $max): self
    {
        return new self($key, 'number', ['required', 'integer', "between:{$min},{$max}"], ['min' => $min, 'max' => $max]);
    }

    /** @param  array<string, array{label: string, description?: string}>  $options  by stored value */
    public static function choice(SnsSettingKey $key, array $options, string $kind = 'choice'): self
    {
        return new self($key, $kind, ['required', 'string', 'in:'.implode(',', array_keys($options))], [
            'options' => array_map(
                static fn (string $value, array $option): array => ['value' => $value, ...$option],
                array_keys($options),
                $options,
            ),
        ]);
    }

    public function help(string $help): self
    {
        $this->help = $help;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toProps(mixed $value): array
    {
        return [
            'name' => $this->key->value,
            'kind' => $this->kind,
            'label' => $this->key->label(),
            'help' => $this->help,
            'value' => $value instanceof BackedEnum ? $value->value : $value,
            ...$this->props,
        ];
    }
}
