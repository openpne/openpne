<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Support\BodyFormat;
use App\Support\BodyRenderer;

/**
 * Only the ID and the start second ever leave this class, both of a fixed alphabet, so whatever a
 * URL slips past the parser can at worst name another video (docs/internals/link-cards.md, "YouTube videos").
 */
final readonly class YoutubeVideo
{
    public const ID_PATTERN = '/\A[A-Za-z0-9_-]{11}\z/';

    /** A start past a day is no video's; capping it keeps an arbitrary number out of the player URL. */
    private const MAX_START = 86400;

    private const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'jp.youtube.com'];

    private const PATH_PREFIXES = ['/shorts/', '/live/', '/embed/', '/v/'];

    /**
     * @param  string  $source  The URL as read from the body: display text only, never an address.
     */
    private function __construct(public string $id, public ?int $start, public string $source) {}

    public static function fromUrl(string $url): ?self
    {
        // OpenPNE 3 bodies keep the query's ampersands as `&amp;`, and OpenPNE 3 read them that way.
        $url = str_replace('&amp;', '&', $url);
        $parts = parse_url($url);

        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || ! in_array($parts['port'] ?? null, [null, 80, 443], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';

        $id = match (true) {
            $host === 'youtu.be' => substr($path, 1),
            ! in_array($host, self::HOSTS, true) => null,
            $path === '/watch' => self::field($query, 'v'),
            default => self::pathId($path),
        };

        if ($id === null || preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }

        return new self($id, self::start(self::field($query, 't') ?? self::field($query, 'start')), $url);
    }

    /**
     * Each video once, in the order the body first links it.
     *
     * @return list<self>
     */
    public static function inText(?string $text, BodyFormat $format): array
    {
        $videos = [];

        foreach (BodyRenderer::urls($text, $format) as $url) {
            $video = self::fromUrl($url);

            if ($video !== null && ! isset($videos[$video->id])) {
                $videos[$video->id] = $video;
            }
        }

        return array_values($videos);
    }

    /** The picture the reader's browser loads from YouTube for the frame (docs/internals/link-cards.md, "YouTube videos"). */
    public function thumbnailUrl(): string
    {
        return 'https://i.ytimg.com/vi/'.$this->id.'/mqdefault.jpg';
    }

    /** Where the frame leads when it cannot open the player in place. */
    public function watchUrl(): string
    {
        return 'https://www.youtube.com/watch?v='.$this->id.($this->start === null ? '' : '&t='.$this->start);
    }

    private static function pathId(string $path): ?string
    {
        foreach (self::PATH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                // Flash-era `/v/<id>&hl=ja` put its options in the path.
                return strtok(substr($path, strlen($prefix)), '&') ?: null;
            }
        }

        return null;
    }

    /**
     * The last value of a plain `name=` field. Not parse_str: past max_input_vars it warns, and the
     * warning would fail the page that renders the body.
     */
    private static function field(string $query, string $name): ?string
    {
        $value = null;

        foreach (explode('&', $query) as $pair) {
            [$key, $raw] = array_pad(explode('=', $pair, 2), 2, '');

            if (urldecode($key) === $name) {
                $value = urldecode($raw);
            }
        }

        return $value;
    }

    /** `90`, `90s`, `1m30s`, `1h2m3s`; anything else plays from the start. */
    private static function start(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/\A(?=\d)(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?\z/', $value, $m) !== 1) {
            return null;
        }

        $seconds = (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);

        return $seconds === 0 ? null : min($seconds, self::MAX_START);
    }
}
