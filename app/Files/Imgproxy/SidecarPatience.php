<?php

declare(strict_types=1);

namespace App\Files\Imgproxy;

use App\Files\ImageProcessorUnavailableException;
use Closure;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * How many PHP processes may wait at once for a sidecar that has gone silent. Each request to it holds one
 * for the whole time limit, and a page asks for many pictures, so without this the whole site would wait
 * (docs/internals/images.md, "A sidecar that does not answer"). Kept in files rather than the cache, whose own server may
 * be the silent one; where they cannot be used, the sidecar is asked as ever.
 */
final readonly class SidecarPatience
{
    /** One asks for a slow picture and the other still finds out that the sidecar answers. */
    private const PROCESSES = 2;

    /** Enough for a few quick pictures ahead of this one. */
    private const WAIT_US = 500_000;

    private const NAP_US = 25_000;

    /** A silence older than this is forgotten. */
    private const REMEMBERED_SECONDS = 600;

    public function __construct(private string $directory) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $ask
     * @param  Closure(Throwable): bool  $ranOut  whether what $ask threw is the end of its time limit
     * @return T
     *
     * @throws ImageProcessorUnavailableException when enough others wait already
     */
    public function run(Closure $ask, Closure $ranOut): mixed
    {
        $place = $this->isSilent() ? $this->place() : null;

        try {
            $answer = $ask();
            @unlink($this->silence());

            return $answer;
        } catch (Throwable $e) {
            if ($ranOut($e)) {
                @mkdir($this->directory, 0777, true);
                @touch($this->silence());
            }

            throw $e;
        } finally {
            if ($place !== null) {
                fclose($place);
            }
        }
    }

    private function isSilent(): bool
    {
        clearstatcache(true, $this->silence());
        $since = @filemtime($this->silence());

        return $since !== false && time() - $since < self::REMEMBERED_SECONDS;
    }

    /** @return resource|null the locked file, which its close or the end of the process lets go; null where files cannot be locked */
    private function place()
    {
        for ($waited = 0; ; $waited += self::NAP_US) {
            for ($i = 1; $i <= self::PROCESSES; $i++) {
                $file = @fopen("{$this->directory}/sidecar-{$i}.lock", 'c');
                if ($file === false) {
                    return null;
                }
                if (@flock($file, LOCK_EX | LOCK_NB, $isTaken)) {
                    return $file;
                }
                fclose($file);
                if (! $isTaken) {
                    return null;
                }
            }

            // Another may have been answered meanwhile.
            if (! $this->isSilent()) {
                return null;
            }
            if ($waited >= self::WAIT_US) {
                throw new ImageProcessorUnavailableException('imgproxy does not answer, and enough requests wait for it.');
            }
            Sleep::usleep(self::NAP_US);
        }
    }

    private function silence(): string
    {
        return "{$this->directory}/sidecar-silent";
    }
}
