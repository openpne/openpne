<?php

declare(strict_types=1);

namespace App\Admin\Settings;

use App\Admin\AdminApp;
use App\Services\SnsSettingService;
use App\Support\OperatorText;
use App\Support\SnsSettingKey;
use BackedEnum;
use Closure;

/** One setting on a {@see SettingsScreen}: how it is drawn, and what a save accepts for it. */
final class SettingField
{
    /**
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $props  what the control of this kind takes besides the label and the help
     */
    private function __construct(
        public readonly SnsSettingKey $key,
        public readonly string $kind,
        public readonly array $rules,
        private readonly array $props = [],
        private ?string $help = null,
        private ?SnsSettingKey $parent = null,
        private ?string $screen = null,
        public private(set) bool $storedByAnySave = false,
        /** The setting that says how this text is written, sent and stored with it. */
        public private(set) ?SnsSettingKey $format = null,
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
        return new self($key, $kind, [array_key_exists('', $options) ? 'present' : 'required', 'string', 'in:'.implode(',', array_keys($options))], [
            'options' => array_map(
                static fn (int|string $value, array $option): array => ['value' => (string) $value, ...$option],
                array_keys($options),
                $options,
            ),
        ]);
    }

    /** One line. Its bounds are the key's own. */
    public static function text(SnsSettingKey $key): self
    {
        return new self($key, 'text', [
            $key->isRequired() ? 'required' : 'present',
            'string',
            'max:'.$key->maxLength(),
            // `email` alone passes a space after a dot, `info. sns@example.com`.
            ...($key->isEmail() ? ['email', 'not_regex:/\s/'] : []),
        ], [
            'required' => $key->isRequired(),
            'email' => $key->isEmail(),
            'placeholder' => (string) $key->default(),
            'maxLength' => $key->maxLength(),
        ]);
    }

    /**
     * Several lines, stored as written.
     *
     * @param  (Closure(string, mixed, Closure): void)|null  $rule  in place of the bound of the key
     */
    public static function textarea(SnsSettingKey $key, int $rows, ?Closure $rule = null): self
    {
        return new self($key, 'textarea', ['present', 'string', $rule ?? self::fitsTheColumn($key)], ['rows' => $rows]);
    }

    /** A textarea with a choice of its format above it (App\Support\OperatorText). */
    public static function operatorText(SnsSettingKey $key, int $rows): self
    {
        $field = self::textarea($key, $rows);
        $field->format = $key->formatKey();

        return $field;
    }

    /** @param  array<string, string>  $options  labels by stored value, one or more to be checked */
    public static function checks(SnsSettingKey $key, array $options): self
    {
        return new self($key, 'checks', ['required', 'array', 'in:'.implode(',', array_keys($options))], [
            'options' => array_map(
                static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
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

    /** Without effect, and so shown as disabled, while the switch it belongs to is off. */
    public function partOf(SnsSettingKey $parent): self
    {
        $this->parent = $parent;

        return $this;
    }

    /** @param  class-string  $screen  that holds more settings of what this one is about */
    public function leadingTo(string $screen): self
    {
        $this->screen = $screen;

        return $this;
    }

    /** For a setting whose row says that an administrator chose it: any save stores the default shown while there is none. */
    public function storedByAnySave(): self
    {
        $this->storedByAnySave = true;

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
            'partOf' => $this->parent?->value,
            'link' => $this->screen !== null && $this->screen::canAccess() ? AdminApp::link($this->screen) : null,
            'value' => $value instanceof BackedEnum ? $value->value : $value,
            ...($this->format === null ? [] : ['format' => [
                'name' => $this->format->value,
                'label' => $this->format->label(),
                'value' => app(SnsSettingService::class)->get($this->format)->value,
                ...OperatorText::html(app(SnsSettingService::class), $this->key),
            ]]),
            ...$this->props,
        ];
    }

    /** In bytes, as the TEXT column counts: a bound in characters would let a multi-byte text overflow it. */
    private static function fitsTheColumn(SnsSettingKey $key): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($key): void {
            if (is_string($value) && strlen($value) > $key->maxBytes()) {
                $fail(__('The :label value is too large.', ['label' => $key->label()]));
            }
        };
    }
}
