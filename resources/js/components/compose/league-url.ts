/** league/commonmark's `UrlAutolinkParser::REGEX` as PHP reads it, copied so the editor ends a bare URL where the server does. */
const LEAGUE_URL_REGEX = String.raw`~
        (
            # Must start with a supported scheme + auth, or "www"
            (?:
                (?:%s)://                                                                                  # protocol
                (?:(?:(?:[\_\.\pL\pN-]++|%%[0-9A-Fa-f]{2})++:)?((?:[\_\.\pL\pN-]++|%%[0-9A-Fa-f]{2})++)@)? # basic auth
            |www\.)
            (?:
                (?:
                    (?:xn--[a-z0-9-]++\.)*+xn--[a-z0-9-]++            # a domain name using punycode
                        |
                    (?:[\pL\pN\pS\pM\-\_]++\.){1,127}[\pL\pN\pM]++    # a multi-level domain name; total length must be 253 bytes or less
                        |
                    [a-z0-9\-\_]++                                    # a single-level domain name
                )\.?
                    |                                                 # or
                \d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}                    # an IP address
                    |                                                 # or
                \[
                    (?:(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){6})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:::(?:(?:(?:[0-9a-f]{1,4})):){5})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){4})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,1}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){3})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,2}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){2})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,3}(?:(?:[0-9a-f]{1,4})))?::(?:(?:[0-9a-f]{1,4})):)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,4}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,5}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,6}(?:(?:[0-9a-f]{1,4})))?::))))
                \]  # an IPv6 address
            )
            (?::[0-9]++)?                                                         # a port (optional)
            (?:/ (?:[\pL\pN\-._\~!$&'()*+,;=:@/]++|%%[0-9A-Fa-f]{2})*+ )?+       # a path
            (?:\? (?:[\pL\pN\-._\~!$&'\[\]()*+,;=:@/?]++|%%[0-9A-Fa-f]{2})*+ )?+ # a query (optional)
            (?:\# (?:[\pL\pN\-._\~!$&'()*+,;=:@/?]++|%%[0-9A-Fa-f]{2})*+ )?+     # a fragment (optional)
        )~ixuA`;

/**
 * The copy in JavaScript: comments, spaces and possessive markers dropped, a run inside a repeated
 * group taken one character at a time, since JavaScript backtracks where PCRE would not.
 */
function compileLeagueUrlRegex(pcre: string): RegExp {
    const body = pcre.slice(1, pcre.lastIndexOf('~'));
    let out = '';
    let inClass = false;
    for (let i = 0; i < body.length; i++) {
        const character = body.charAt(i);
        if (character === '\\') {
            const next = body.charAt(i + 1);
            i++;
            if ('pP'.includes(next)) {
                out += `\\${next}{${body.charAt(i + 1)}}`;
                i++;
            } else {
                out += '_~#'.includes(next) ? next : `\\${next}`;
            }
        } else if (inClass) {
            out += character;
            inClass = character !== ']';
        } else if (character === '[') {
            out += character;
            inClass = true;
        } else if (character === '#') {
            i = body.indexOf('\n', i);
        } else if (/\s/.test(character)) {
            continue;
        } else if (character === '+' && '+*?}'.includes(out.slice(-1))) {
            continue;
        } else {
            out += character;
        }
    }
    const puny = '(?:xn--[a-z0-9-]+\\.)*xn--[a-z0-9-]+';
    if (!out.includes(puny) || out.split(']+|%%').length !== 6) {
        throw new Error('league/commonmark changed UrlAutolinkParser::REGEX');
    }
    out = out
        .replace(puny, '(?=(?<puny>(?:xn--[a-z0-9-]+\\.)*))\\k<puny>xn--[a-z0-9-]+')
        .replaceAll(']+|%%', ']|%%')
        .replace('%s', 'http|https|ftp')
        .replaceAll('%%', '%');
    return new RegExp(`^${out}`, 'iu');
}

const LEAGUE_URL = compileLeagueUrlRegex(LEAGUE_URL_REGEX);
const NON_ASCII = /[\u0080-\u{10FFFF}]/u;

/** The prefixes league reads a bare URL at, in any case. */
export const BARE_URL_PREFIX = /^(?:www\.|https?:\/\/|ftp:\/\/)/i;

/** league's UrlAutolinkParser::ALLOWED_AFTER: the server links a bare URL only after one of these. */
export const URL_MAY_FOLLOW = new Set(['', ' ', '\t', '\n', '\v', '\f', '\r', '*', '_', '~', '(']);

export interface ServerUrl {
    /** The characters the server takes from the start: the link's text, or a refused authority as text. */
    length: number;
    href: string | null;
    /** Whether the server shortened league's URL, after which it links no bare URL starting inside league's. */
    shortened: boolean;
}

function authorityStart(url: string): number {
    return /^www\./i.test(url) ? 0 : url.indexOf('://') + 3;
}

/** UrlAutolinkParser::parse()'s trailing rules, then AsciiUrlAutolinkParser's, which repeat them; PHP chops the parentheses by bytes. */
function trimTrailing(url: string): string {
    let trimmed = url.replace(/[?!.,:*_~]+$/, '');
    const entity = /&[A-Za-z0-9]+;$/.exec(trimmed);
    if (entity && entity.index > 0) {
        trimmed = trimmed.slice(0, entity.index);
    }
    const unmatched = trimmed.split(')').length - trimmed.split('(').length;
    if (trimmed.endsWith(')') && unmatched > 0) {
        trimmed = trimmed.slice(0, -unmatched);
    }
    return trimmed;
}

function link(url: string): string {
    return url.startsWith('www.') ? `http://${url}` : url;
}

/** league's URL at the start of text, trimmed; null where league reads none. */
function leagueUrl(text: string): string | null {
    const match = LEAGUE_URL.exec(text);
    return match ? trimTrailing(match[0]) : null;
}

/** League's URL runs on through non-ASCII text, so it is read only as far as the cut looks. */
function boundForCut(text: string): string {
    const stop = text.search(/[\s\u0080-\u{10FFFF}]/u);
    if (stop < 0 || /\s/.test(text.charAt(stop))) {
        return text;
    }
    const start = authorityStart(text);
    const authority = text.slice(start).search(/[\s/?#]/);
    let end = Math.max(stop, authority < 0 ? text.length : start + authority) + 1;
    // Past the characters the trailing rules would drop, to see whether anything follows the authority.
    while ('?!.,:*_~'.includes(text.charAt(end)) && end < text.length) {
        end++;
    }
    return text.slice(0, end + 1);
}

/**
 * How the server reads a bare URL at the start of text (docs/internals/body-text.md, "Bare URLs"),
 * which it reads only after a character in URL_MAY_FOLLOW.
 */
export function readServerUrl(text: string): ServerUrl | null {
    if (!BARE_URL_PREFIX.test(text)) {
        return null;
    }
    const label = leagueUrl(boundForCut(text));
    if (label === null) {
        return null;
    }
    const cutAt = label.search(NON_ASCII);
    if (cutAt < 0) {
        return { length: label.length, href: link(label), shortened: false };
    }

    const start = authorityStart(label);
    const authority = label.slice(start).search(/[/?#]/);
    const authorityEnd = authority < 0 ? label.length : start + authority;
    const at = label.slice(start, authorityEnd).lastIndexOf('@');
    const hostStart = at < 0 ? start : start + at + 1;
    const pointsElsewhere =
        cutAt < authorityEnd &&
        (cutAt <= hostStart ||
            !/[A-Za-z0-9]/.test(label.charAt(cutAt - 1)) ||
            (authorityEnd < label.length && /:\d+$/.test(label.slice(cutAt, authorityEnd))));
    if (pointsElsewhere) {
        return { length: authorityEnd, href: null, shortened: true };
    }
    const cut = trimTrailing(label.slice(0, cutAt));
    return { length: cut.length, href: link(cut), shortened: true };
}

/** The length of league's whole URL at the start of text, within which a shortened URL blocks others. */
export function leagueUrlLength(text: string): number {
    return leagueUrl(text)?.length ?? 0;
}
