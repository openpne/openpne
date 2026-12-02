<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Vite;

trait RecordsViteEntries
{
    /** Wraps the faked Vite so a test can read which entries a page asked for. */
    private function recordViteEntries(): object
    {
        $vite = new class(app(Vite::class))
        {
            /** @var list<string> */
            public array $entries = [];

            public function __construct(private readonly object $inner) {}

            public function __invoke(string|array $entrypoints, ?string $buildDirectory = null): mixed
            {
                array_push($this->entries, ...(array) $entrypoints);

                return ($this->inner)($entrypoints, $buildDirectory);
            }

            /** @param  array<int, mixed>  $parameters */
            public function __call(string $method, array $parameters): mixed
            {
                return $this->inner->{$method}(...$parameters);
            }

            public function __toString(): string
            {
                return (string) $this->inner;
            }
        };
        $this->swap(Vite::class, $vite);

        return $vite;
    }
}
