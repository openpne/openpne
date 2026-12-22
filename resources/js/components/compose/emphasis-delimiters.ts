/**
 * Which `*`, `_` and `~` in a Markdown text are emphasis, decided as the server decides it
 * (docs/internals/body-text.md, "Emphasis beside Japanese"). Reading a body uses it to open what the
 * server shows; saving uses it to write marks the server will read back.
 */

type DelimiterChar = '*' | '_' | '~';

interface Run {
    char: DelimiterChar;
    /** Where the characters not yet paired start. */
    start: number;
    /** How many of them there are. */
    length: number;
    originalLength: number;
    canOpen: boolean;
    canClose: boolean;
}

export interface EmphasisPair {
    /** 2 for `**`, `__` and `~~`, 1 for a single mark. */
    width: number;
    /** Where the opening mark starts and the closing mark starts. */
    open: number;
    close: number;
}

/** As PCRE's `\s` and `\pZ`, which JavaScript's `\s` differs from at a few characters. */
const WHITESPACE = /^[\p{Z}\t-\r\u0085\u180E]$/u;
const PUNCTUATION = /^[\p{P}\p{S}]$/u;

/** These three match App\Support\CjkEmphasisParser (pinned by test), so CJK is code points: the two engines read \p{Han} differently. */
const CJK = /^[\u{1100}-\u{11FF}\u{2E80}-\u{9FFF}\u{A960}-\u{A97F}\u{AC00}-\u{D7FF}\u{F900}-\u{FAFF}\u{FE30}-\u{FE4F}\u{FF00}-\u{FFEF}\u{1B000}-\u{1B16F}\u{20000}-\u{3FFFF}]$/u;
const NEVER_STARTS_BOLD = /^[\p{Pe}、。，．､｡：；,.:;]$/u;
const NEVER_ENDS_BOLD = /^[\p{Ps}\p{Pi}]$/u;

function characterBefore(text: string, at: number): string {
    return Array.from(text.slice(Math.max(0, at - 2), at)).at(-1) ?? '\n';
}

function characterAfter(text: string, at: number): string {
    const codePoint = text.codePointAt(at);

    return codePoint === undefined ? '\n' : String.fromCodePoint(codePoint);
}

/** Whether a run of `length` `char` between these two characters may open and may close emphasis. */
function flanking(char: DelimiterChar, length: number, before: string, after: string): { canOpen: boolean; canClose: boolean } {
    const beforeSpace = WHITESPACE.test(before);
    const afterSpace = WHITESPACE.test(after);
    const beforePunctuation = PUNCTUATION.test(before);
    const afterPunctuation = PUNCTUATION.test(after);
    const left = !afterSpace && (!afterPunctuation || beforeSpace || beforePunctuation);
    const right = !beforeSpace && (!beforePunctuation || afterSpace || afterPunctuation);
    if (char === '_') {
        return { canOpen: left && (!right || beforePunctuation), canClose: right && (!left || afterPunctuation) };
    }
    const relaxed = length >= 2 && (CJK.test(before) || CJK.test(after));

    return {
        canOpen: left || (relaxed && afterPunctuation && !NEVER_STARTS_BOLD.test(after)),
        canClose: right || (relaxed && beforePunctuation && !NEVER_ENDS_BOLD.test(before)),
    };
}

/** How many characters of each run a pair uses, or 0 when the two cannot pair, as league's delimiter processors. */
function pairWidth(opener: Run, closer: Run): number {
    if (opener.char !== closer.char) {
        return 0;
    }
    if (opener.char === '~') {
        return opener.length === closer.length && opener.length <= 2 ? opener.length : 0;
    }
    if (
        (opener.canClose || closer.canOpen) &&
        closer.originalLength % 3 !== 0 &&
        (opener.originalLength + closer.originalLength) % 3 === 0
    ) {
        return 0;
    }

    return opener.length >= 2 && closer.length >= 2 ? 2 : 1;
}

/**
 * Every emphasis pair in `text`, by where its opening mark starts (CommonMark, "An algorithm for
 * parsing nested emphasis and links"). `masked` has whatever is not emphasis syntax replaced, at the
 * same length; what stands beside a mark is read from `text`, where an escaped bracket is still one.
 */
export function emphasisPairs(masked: string, text: string): Map<number, EmphasisPair> {
    const pairs = new Map<number, EmphasisPair>();
    const openers: Run[] = [];
    // How deep a failed search looked, so a run of closers that never pair is not searched again and again.
    const searchedBelow = new Map<string, number>();

    for (const match of masked.matchAll(/\*+|_+|~+/g)) {
        const char = match[0][0] as DelimiterChar;
        const length = match[0].length;
        const run: Run = {
            char,
            start: match.index,
            length,
            originalLength: length,
            ...flanking(char, length, characterBefore(text, match.index), characterAfter(text, match.index + length)),
        };

        while (run.canClose && run.length > 0) {
            const key = `${char}${run.canOpen}${run.originalLength % 3}${Math.min(run.length, 3)}`;
            const bottom = searchedBelow.get(key) ?? -1;
            let at = openers.length - 1;
            while (at >= 0 && openers[at]!.start > bottom && !pairWidth(openers[at]!, run)) {
                at--;
            }
            const opener = openers[at];
            if (!opener || opener.start <= bottom) {
                searchedBelow.set(key, openers.at(-1)?.start ?? -1);
                break;
            }
            const width = pairWidth(opener, run);
            opener.length -= width;
            const open = opener.start + opener.length;
            pairs.set(open, { width, open, close: run.start });
            run.start += width;
            run.length -= width;
            openers.length = opener.length > 0 ? at + 1 : at;
        }

        if (run.canOpen && run.length > 0) {
            openers.push(run);
        }
    }

    return pairs;
}

/** Unicode noncharacters, which no text holds: the serializer's marks carry them until settleMarks() removes them. */
const OPENS = '\uFDD0';
const CLOSES = '\uFDD1';

/** Wraps `content` in a mark that settleMarks() can tell from the same characters in the text. */
export function pendingMark(mark: string, content: string): string {
    return `${pendingTags(mark).open}${content}${pendingTags(mark).close}`;
}

export function pendingTags(mark: string): { open: string; close: string } {
    return { open: OPENS + mark, close: CLOSES + mark };
}

function characterReference(character: string): string {
    return `&#${character.codePointAt(0)};`;
}

/**
 * Makes each pending mark one the server reads as emphasis. Where the text around a mark prevents it
 * (bold `/a` right after `abc`), the neighbour outside the mark is written as a character reference: it shows as the
 * same character, and its `&` or `;` is punctuation, beside which the mark counts.
 */
export function settleMarks(markdown: string): string {
    if (!markdown.includes(OPENS)) {
        return markdown;
    }

    let text = '';
    const runs: { start: number; end: number; opens: boolean; closes: boolean }[] = [];
    const add = (start: number, end: number, opens: boolean) => {
        const last = runs.at(-1);
        if (last && last.end === start && text[last.start] === text[start]) {
            last.end = end;
            last.opens ||= opens;
            last.closes ||= !opens;
        } else {
            runs.push({ start, end, opens, closes: !opens });
        }
    };
    for (const [piece] of markdown.matchAll(/[\uFDD0\uFDD1](?:\*+|_+|~+)|[^]/g)) {
        const pending = piece[0] === OPENS || piece[0] === CLOSES;
        const mark = pending ? piece.slice(1) : piece;
        text += mark;
        if (pending && mark !== '') {
            add(text.length - mark.length, text.length, piece[0] === OPENS);
        }
    }

    const references = new Map<number, string>();
    const isWord = (character: string) => !WHITESPACE.test(character) && !PUNCTUATION.test(character);
    // A reference is punctuation to the marks on both its sides, so one can call for another.
    for (let count = -1; count !== references.size; ) {
        count = references.size;
        for (const { start, end, opens, closes } of runs) {
            const before = characterBefore(text, start);
            const after = characterAfter(text, end);
            const { canOpen, canClose } = flanking(
                text[start] as DelimiterChar,
                end - start,
                references.has(start - before.length) ? ';' : before,
                references.has(end) ? '&' : after,
            );
            if (opens && !canOpen && isWord(before)) {
                references.set(start - before.length, before);
            }
            if (closes && !canClose && isWord(after)) {
                references.set(end, after);
            }
        }
    }

    let settled = '';
    let from = 0;
    for (const [at, character] of [...references].sort(([a], [b]) => a - b)) {
        settled += text.slice(from, at) + characterReference(character);
        from = at + character.length;
    }

    return settled + text.slice(from);
}
