<?php

declare(strict_types=1);

namespace App\Features\Search\Ranked;

/** Many short texts folded and searched as one long string, which takes far fewer calls than one by one. */
final class JoinedTexts
{
    private readonly string $all;

    /** @var list<int> where each text ends */
    private array $ends = [];

    /** @param  list<string>  $texts */
    public function __construct(array $texts)
    {
        $this->all = SearchWords::fold(implode("\n", str_replace("\n", '', $texts)));
        for ($at = -1, $i = count($texts); $i > 1; $i--) {
            $this->ends[] = $at = strpos($this->all, "\n", $at + 1);
        }
        $this->ends[] = strlen($this->all);
    }

    /**
     * @param  array<string, float>  $unit
     * @return array<int, float> the texts that hold any of these, with the most any of them counts
     */
    public function met(array $unit): array
    {
        $met = [];
        foreach ($unit as $needle => $strength) {
            $needle = (string) $needle;
            $row = 0;
            $at = 0;
            while (($at = strpos($this->all, $needle, $at)) !== false) {
                while ($this->ends[$row] <= $at) {
                    $row++;
                }
                $met[$row] = max($met[$row] ?? 0, $strength);
                $at = $this->ends[$row];
            }
        }

        return $met;
    }
}
