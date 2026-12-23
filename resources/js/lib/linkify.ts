/**
 * The URL regex and the 57-char visible truncation are kept in lockstep
 * with App\Support\BodyText, with the shared cases pinned on both sides (docs/internals/body-text.md,
 * "Render authority is the server"). Where a link opens is decided one level up, by <BodyLink>.
 */
export type Segment = { type: 'text'; value: string } | { type: 'url'; href: string; visible: string };

/** BodyText::URL, same source; no u or i flag, so every class stays ASCII. */
const URL = /((?<![A-Za-z0-9_])[Hh][Tt][Tt][Pp][Ss]?:\/\/[!#-;=?-~]+[#-(*+\-/-9=@-[\\^-~])/g;

/** BodyText::OPEN_AUTHORITY, same source. */
const OPEN_AUTHORITY = /^[^:]+:\/\/(?![^/?#@]*:[0-9]+\.$)[^/?#]*[._@-]$/;

/** BodyText::HOST_GOES_ON, same source. */
const HOST_GOES_ON = /^\.?(?![!-~])(?:[\p{L}\p{N}\p{M}]|\p{S}[\p{L}\p{N}\p{S}\p{M}_-]*\.(?:[\p{L}\p{N}]|(?![!-~])\p{S}))/u;

/** BodyText::VISIBLE_URL_LIMIT. */
const VISIBLE_URL_LIMIT = 57;

/** BodyText::isCutInHost(). */
function isCutInHost(url: string, after: string): boolean {
    const written = after.startsWith('.') ? `${url}.` : url;

    return OPEN_AUTHORITY.test(written) && HOST_GOES_ON.test(after);
}

export function linkify(text: string | null | undefined): Segment[] {
    // String.split with a captured delimiter yields [text, url, text, url, …] — URLs land on the odd
    // indices, matching PHP's PREG_SPLIT_DELIM_CAPTURE.
    return String(text ?? '')
        .split(URL)
        .map((part, i, parts): Segment => {
            if (i % 2 === 0 || isCutInHost(part, parts[i + 1] ?? '')) {
                return { type: 'text', value: part };
            }

            const visible = part.length > VISIBLE_URL_LIMIT ? `${part.slice(0, VISIBLE_URL_LIMIT)}...` : part;

            return { type: 'url', href: part, visible };
        });
}
