<?php

declare(strict_types=1);

namespace App\Admin\Settings;

/** Settings drawn in one box; it carries a heading only where it names a part of the screen. */
final readonly class SettingSection
{
    /** @param  list<SettingField>  $fields */
    private function __construct(public array $fields, private ?string $title = null, private ?string $description = null) {}

    public static function of(SettingField ...$fields): self
    {
        return new self(array_values($fields));
    }

    public function titled(string $title, ?string $description = null): self
    {
        return new self($this->fields, $title, $description);
    }

    public function described(string $description): self
    {
        return new self($this->fields, $this->title, $description);
    }

    /**
     * @param  callable(SettingField): mixed  $value
     * @return array<string, mixed>
     */
    public function toProps(callable $value): array
    {
        return [
            'title' => $this->title,
            'description' => $this->description,
            'fields' => array_map(static fn (SettingField $field): array => $field->toProps($value($field)), $this->fields),
        ];
    }
}
