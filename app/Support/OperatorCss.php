<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The custom CSS as the site serves it (docs/internals/security.md, "Administrator content"): outside raw-HTML mode
 * a reference to another host is emptied, so the stylesheet has a member's browser contact no host but the site.
 *
 * It splits the text the way CSS Syntax Level 3 tokenizes it, so what a browser reads as a string or a URL is what is
 * checked, escapes decoded. Every string is checked wherever it stands: `@import`, `image-set()` and a custom property
 * handed to either take a URL as a plain string.
 */
final class OperatorCss
{
    private const ESCAPE = '\\\\(?:[0-9a-fA-F]{1,6}(?:\r\n|[ \t\r\n\f])?|[^\r\n\f0-9a-fA-F])';

    private const NAME = '(?:[-_a-zA-Z0-9\x00]|[^\x00-\x7F]|'.self::ESCAPE.')';

    /** What CSS Syntax no longer takes into a name. Browsers still do, so where the two readings differ served() settles it. */
    private const FORMER_NAME = '[^\x00-\x7F\x{B7}\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{37D}\x{37F}-\x{1FFF}\x{200C}\x{200D}\x{203F}\x{2040}\x{2070}-\x{218F}\x{2C00}-\x{2FEF}\x{3001}-\x{D7FF}\x{F900}-\x{FDCF}\x{FDF0}-\x{FFFD}\x{10000}-\x{10FFFF}]';

    private const TOKEN = '~\G(?:'
        .'/\*.*?(?:\*/|\z)'
        .'|<!--'
        .'|(?<string>"(?:[^"\\\\\r\n\f]|\\\\(?:\r\n|[\r\n\f]|\z)|'.self::ESCAPE.')*+"?|\'(?:[^\'\\\\\r\n\f]|\\\\(?:\r\n|[\r\n\f]|\z)|'.self::ESCAPE.')*+\'?)'
        // `@url(` and `#url(` are a name and a parenthesis, not a URL.
        .'|[@#]'.self::NAME.'++'
        .'|(?<url>'.self::NAME.'++)\('
        .'|'.self::NAME.'++'
        .'|.)~su';

    /**
     * An SVG of comments and tags alone, no text but a title's, whose attributes hold nothing an address needs (":", "/",
     * "\" or an entity), but for the namespaces, and the ":" of a `style` that has no string and calls no function. What does not match is
     * emptied, so list what is safe here, never what is not.
     */
    private const PLAIN_SVG = '~\A\s*+(?:<\?xml(?:\s++(?:version|encoding|standalone)=(?:"(?:1\.0|utf-8|yes|no)"|\'(?:1\.0|utf-8|yes|no)\'))++\s*+\?>)?+'
        .'(?:\s++|<!--(?:(?!--)[\s\x20-\x7E])*+-->|<(?:title|desc)>(?:(?![<&])[\s\x20-\x7E])*+(?=</)|</?[a-z][\w.:-]*+(?:\s++(?:'
        .'xmlns(?::\w++)?\s*+=\s*+(?:"http://www\.w3\.org/[\w/]*+"|\'http://www\.w3\.org/[\w/]*+\')'
        .'|style\s*+=\s*+(?:"(?:(?!["\'<&/\\\\(@])[\s\x20-\x7E])*+"|\'(?:(?!["\'<&/\\\\(@])[\s\x20-\x7E])*+\')'
        .'|[a-z][\w.:-]*+\s*+=\s*+(?:"(?:(?!["<&:/\\\\])[\s\x20-\x7E])*+"|\'(?:(?![\'<&:/\\\\])[\s\x20-\x7E])*+\')'
        .'))*+\s*+/?>)++\z~i';

    /** What an emptied reference becomes: an empty one would name the stylesheet itself. */
    private const NOWHERE = 'about:invalid';

    public static function served(string $css): string
    {
        return OperatorContent::rawHtml() ? $css : self::withoutOtherHosts($css)[0];
    }

    /** The digest of what served() returned, for the stylesheet's URL and its ETag. */
    public static function version(string $served): string
    {
        return hash('xxh128', $served);
    }

    /** @return list<string> the references served() empties, in order */
    public static function otherHosts(string $css): array
    {
        return OperatorContent::rawHtml() ? [] : self::withoutOtherHosts($css)[1];
    }

    /** @return array{string, list<string>} */
    private static function withoutOtherHosts(string $css): array
    {
        // Read as the browser will: it drops one byte order mark, so none may begin what is served, and malformed bytes
        // are read differently by each reader.
        $css = Utf8::scrub($css);
        $css = (string) preg_replace('/^\x{FEFF}++/u', '', $css);

        $out = '';
        $found = [];
        $offset = 0;
        $length = strlen($css);
        // The at-keyword last met in the statement being read, whether a block has begun anywhere, and the last token
        // that is not a space or a comment.
        $rule = '';
        $blocks = false;
        $previous = '';

        while ($offset < $length) {
            if (preg_match(self::TOKEN, $css, $m, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                // Fail closed: what cannot be split is not served.
                return ['', [...$found, mb_strcut($css, $offset, 100, 'UTF-8')]];
            }
            $token = $m[0];

            // A name before a parenthesis whose end alone is `url`, so that it is `url(` or not by which reading a browser follows.
            $called = ($m['url'] ?? null) !== null || (in_array($token[0], ['@', '#'], true) && ($css[$offset + strlen($token)] ?? '') === '(');
            if ($called && preg_match('~^(.*'.self::FORMER_NAME.')('.self::NAME.'++)\(?$~su', $token, $name) === 1
                && strtolower(self::unescape($name[2])) === 'url') {
                $offset += strlen($name[1]);
                $out .= $previous = '?';

                continue;
            }

            $offset += strlen($token);
            $value = null;

            if (($m['string'] ?? null) !== null) {
                $quote = $token[0];
                $value = self::unescape(rtrim(substr($token, 1), $quote));
                // Outside an `@import` and a function it can be text, as in `content`, and is left with nothing to print.
                $emptied = $quote.($rule === 'import' || str_ends_with($previous, '(') ? self::NOWHERE : '').$quote;
            } elseif (($m['url'] ?? null) !== null && strtolower(self::unescape($m['url'])) === 'url'
                && preg_match('~\G[ \t\r\n\f]*+(?!["\'])((?:'.self::ESCAPE.'|[^)])*+)\)?~su', $css, $url, 0, $offset) === 1) {
                // An unquoted url( runs to the next unescaped ")", through quotes and comment marks alike.
                $offset += strlen($url[0]);
                $token .= $url[0];
                $value = self::unescape($url[1]);
                $emptied = 'url('.self::NOWHERE.')';
            } elseif ($token[0] === '@') {
                $rule = strtolower(self::unescape(substr($token, 1)));
            } elseif (in_array($token, [';', '{', '}'], true)) {
                $rule = '';
                $blocks = $blocks || $token === '{';
            }

            // Only two places are left unchecked, as neither is ever fetched: the name an `@namespace` gives, which a browser
            // takes only before the first block, where no declaration can be; and the string an attribute selector compares.
            $exempt = ($rule === 'namespace' && ! $blocks) || ($previous === '=' && ($m['string'] ?? null) !== null);

            if ($value !== null && ! $exempt && self::leavesTheSite($value, $rule === 'import')) {
                $found[] = trim($value);
                $token = $emptied;
            }

            if (trim($token) !== '' && ! str_starts_with($token, '/*')) {
                $previous = $token;
            }
            $out .= $token;
        }

        return [$out, $found];
    }

    private static function unescape(string $text): string
    {
        return (string) preg_replace_callback(
            '~\\\\(?:([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?|(\r\n|[\r\n\f])|(.))~su',
            static function (array $m): string {
                if (($m[1] ?? '') !== '') {
                    $code = (int) hexdec($m[1]);

                    return $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : mb_chr($code, 'UTF-8');
                }

                return $m[3] ?? '';
            },
            $text,
        );
    }

    /**
     * Read as a browser's URL parser does: outer controls and spaces and any tab or line break are dropped, and "\" is "/".
     *
     * @param  bool  $stylesheet  a `data:` one could hold references of its own, whatever type it names
     */
    private static function leavesTheSite(string $url, bool $stylesheet): bool
    {
        $url = str_replace(["\t", "\r", "\n"], '', $url);
        $url = (string) preg_replace('/^[\x00-\x20]+|[\x00-\x20]+$/D', '', $url);

        if (preg_match('#^data:#i', $url) === 1) {
            // Without its comma it is no data: URL but text, as in `content: "Data: "`.
            return str_contains($url, ',') && ($stylesheet || ! self::isPlainData($url));
        }
        $url = strtr($url, '\\', '/');
        // `content: "Note: ..."` is text: a scheme no stylesheet fetches from needs no emptying.
        if (preg_match('#^(?:(?:https?|ftp|wss?|blob|filesystem):|(?=//))(?<rest>.*)$#isu', $url, $m) !== 1) {
            return false;
        }
        // A bare "//" or "https://", as an external-link mark or selector has it, names no host to ask.
        if (trim($m['rest'], '/') === '') {
            return false;
        }
        if (preg_match('#^(?:https?:)?//(?<host>\[[0-9a-f:.]+\]|[^/?\#:@%\[\]]+)(?::\d*)?(?:[/?\#]|$)#iuD', $url, $m) !== 1) {
            return true;
        }

        return self::hostName($m['host']) !== self::hostName((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /** Whether a `data:` URL is an image or a font. With a fragment it can be a document instead, as an inline SVG filter is. */
    private static function isPlainData(string $url): bool
    {
        if (preg_match('#^data:(?:image|font|application)/#i', $url) !== 1) {
            return false;
        }
        if (! str_contains($url, '#') || preg_match('#^data:(?![^,]*xml)(?:font/|image/(?:png|gif|jpe?g|webp|avif|bmp)[;,]|application/(?:x-)?font)#i', $url) === 1) {
            return true;
        }

        [$type, $body] = explode(',', $url, 2);
        $body = rawurldecode(explode('#', $body, 2)[0]);
        if (stripos($type, 'base64') !== false) {
            $body = preg_match('/; *base64$/iD', $type) === 1 ? (string) base64_decode($body) : '';
        }

        return preg_match(self::PLAIN_SVG, $body) === 1;
    }

    private static function hostName(string $host): string
    {
        // An address in Japanese letters and its xn-- form are one host; "ß" and "ss" are two, as to a browser.
        // Older ICU data still turns the capital "ẞ" into "ss".
        return preg_match('/[^\x00-\x7F]/', $host) === 1
            ? (idn_to_ascii(str_replace('ẞ', 'ß', $host), IDNA_NONTRANSITIONAL_TO_ASCII) ?: $host)
            : strtolower($host);
    }
}
