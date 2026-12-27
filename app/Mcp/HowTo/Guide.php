<?php

declare(strict_types=1);

namespace App\Mcp\HowTo;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use App\Support\SurfaceMode;

/** What a person does on this site, as it is set now, to have one thing done; or why they cannot. */
final readonly class Guide
{
    /**
     * @param  list<Step>  $steps  empty where it cannot be done
     * @param  list<string>  $facts  what follows from it, in English
     * @param  list<string>  $screenSays  keys of sentences the screen itself shows about it
     */
    private function __construct(
        public ?string $cannot,
        public array $steps,
        public array $facts,
        public array $screenSays,
        public bool $signedOut = false,
    ) {}

    /**
     * @param  list<Step>  $steps
     * @param  list<string>  $facts
     * @param  list<string>  $screenSays
     */
    public static function steps(array $steps, array $facts = [], array $screenSays = []): self
    {
        return new self(null, $steps, $facts, $screenSays);
    }

    /** Followed by somebody who has not signed in, whom the site cannot show the look they chose. */
    public function whileSignedOut(): self
    {
        return new self($this->cannot, $this->steps, $this->facts, $this->screenSays, true);
    }

    /** @param  list<string>  $facts */
    public static function cannot(string $why, array $facts = []): self
    {
        return new self($why, [], $facts, []);
    }

    /** @return list<Surface> the looks this site serves, the one an undecided member gets first */
    public static function looks(): array
    {
        $mode = self::mode();
        $first = $mode->defaultSurface();

        return $mode->coexists() ? [$first, $first === Surface::Modern ? Surface::Classic : Surface::Modern] : [$first];
    }

    /** @return array<string, Surface> who meets it => the look */
    public function shownTo(): array
    {
        $looks = self::looks();
        if (count($looks) === 1) {
            return ['everybody' => $looks[0]];
        }
        if (! $this->signedOut) {
            return $looks[0] === Surface::Modern
                ? ['whoever has chosen nothing, and everybody on a phone' => Surface::Modern, 'whoever chose it, on a computer' => Surface::Classic]
                : ['whoever has chosen nothing, on a computer' => Surface::Classic, 'whoever chose it, and everybody on a phone' => Surface::Modern];
        }

        return $looks[0] === Surface::Modern ? ['everybody who has not signed in' => Surface::Modern] : ['whoever has not signed in, on a computer' => Surface::Classic, 'whoever has not signed in, on a phone' => Surface::Modern];
    }

    /** For a fact that is not the same on both looks: what is so on those this site serves. */
    public static function perLook(string $modern, string $classic): string
    {
        return implode('; ', array_filter(array_map(static fn (Surface $look): string => $look === Surface::Modern ? $modern : $classic, self::looks())));
    }

    private static function mode(): SurfaceMode
    {
        /** @var SurfaceMode */
        return app(SnsSettingService::class)->get(SnsSettingKey::SurfaceMode);
    }

    /** @return list<string> */
    public function stepsOn(Surface $look): array
    {
        return array_values(array_map(
            static fn (Step $step): string => $step->text(),
            array_filter($this->steps, static fn (Step $step): bool => $step->isOn($look)),
        ));
    }
}
