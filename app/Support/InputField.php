<?php

declare(strict_types=1);

namespace App\Support;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** One thing a feature takes, whichever door it comes in by (docs/internals/feature-modules.md, "What a feature takes"). */
final readonly class InputField
{
    /**
     * @param  string  $label  what the site's own messages call it
     * @param  list<mixed>  $rules  Laravel's, those of $max and $choices left out
     * @param  int|null  $max  characters
     * @param  class-string<BackedEnum>|null  $choices
     */
    public function __construct(
        public string $column,
        public string $label,
        private array $rules,
        public ?int $max = null,
        public ?string $choices = null,
    ) {}

    /** @return list<mixed> */
    public function rules(): array
    {
        return [
            ...$this->rules,
            ...($this->max === null ? [] : ['string', 'max:'.$this->max]),
            ...($this->choices === null ? [] : [Rule::enum($this->choices)]),
        ];
    }

    /** What stands in the record, as it would be sent. */
    public function of(Model $record): mixed
    {
        $value = $record->getAttribute($this->column);

        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => $value,
        };
    }
}
