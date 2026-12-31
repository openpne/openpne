<?php

declare(strict_types=1);

namespace App\Mcp\HowTo;

use App\Support\Surface;

/**
 * One thing a person does on a screen. The word they look for is the key the screen itself translates, so it is in their language and
 * changes with the screen; HowToTest looks for it in the source of the page the step is on.
 */
final readonly class Step
{
    /** In a parameter: a number the person has, told as {id}. route() takes braces for a parameter left out. */
    public const NUMBER = 'NUMBER-HERE';

    /**
     * @param  string|null  $route  where an opening step leads
     * @param  array<string, mixed>  $parameters
     * @param  string|null  $word  the key of what is pressed, filled in or chosen
     * @param  string|null  $choice  the key of what to choose there
     * @param  Surface|null  $look  null: both have it
     * @param  array<string, string|int>  $filled  what the screen puts in the word
     */
    private function __construct(
        public string $does,
        public ?string $route = null,
        public array $parameters = [],
        public ?string $word = null,
        public ?string $choice = null,
        public string $note = '',
        public ?Surface $look = null,
        public array $filled = [],
    ) {}

    /** @param  array<string, mixed>  $parameters */
    public static function open(string $route, array $parameters = [], string $note = ''): self
    {
        return new self('Open', $route, $parameters, note: $note);
    }

    /** @param  array<string, string|int>  $filled  what the screen puts in the word */
    public static function press(string $word, string $note = '', array $filled = []): self
    {
        return new self('Press', word: $word, note: $note, filled: $filled);
    }

    public static function fill(string $word, string $note = ''): self
    {
        return new self('Fill in', word: $word, note: $note);
    }

    public static function tick(string $word, string $note = ''): self
    {
        return new self('Tick', word: $word, note: $note);
    }

    public static function untick(string $word, string $note = ''): self
    {
        return new self('Untick', word: $word, note: $note);
    }

    /** @param  array<string, string|int>  $filled  what the screen puts in the word */
    public static function choose(string $word, ?string $choice, string $note = '', array $filled = []): self
    {
        return new self('Under', word: $word, choice: $choice, note: $note, filled: $filled);
    }

    public function onlyOn(Surface $look): self
    {
        return new self($this->does, $this->route, $this->parameters, $this->word, $this->choice, $this->note, $look, $this->filled);
    }

    public function isOn(Surface $look): bool
    {
        return $this->look === null || $this->look === $look;
    }

    /** @return list<string> */
    public function words(): array
    {
        return array_values(array_filter([$this->word, $this->choice], static fn (?string $word): bool => $word !== null));
    }

    /** The word as the screen shows it. */
    public function shown(): ?string
    {
        return $this->word === null ? null : __($this->word, $this->filled);
    }

    public function url(): ?string
    {
        return $this->route === null ? null : str_replace(self::NUMBER, '{id}', route($this->route, $this->parameters));
    }

    public function text(): string
    {
        $said = match (true) {
            $this->route !== null => "Open {$this->url()}",
            $this->choice !== null => $this->does.' “'.$this->shown().'” choose “'.__($this->choice).'”',
            $this->does === 'Under' => 'At “'.$this->shown().'” choose',
            default => $this->does.' “'.$this->shown().'”',
        };

        return $said.($this->note === '' ? '.' : ($this->does === 'Under' && $this->choice === null ? " {$this->note}." : ": {$this->note}"));
    }
}
