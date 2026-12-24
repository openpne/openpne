import { codePointLength } from '../code-points.ts';

/** App\Features\Stickers\WordSticker::offered(). */
export interface OfferedStickers {
    words: string[];
    looks: string[];
    /** In code points. */
    maxLength: number;
}

/** The answer App\Features\Stickers\WordSticker::fits() gives. */
export function fitsSticker(words: string, maxLength: number): boolean {
    return words !== '' && codePointLength(words) <= maxLength && !words.includes('\n');
}

/** A browser without a segmenter draws the words on one line. */
const pieces = (text: string, granularity: 'grapheme' | 'word'): string[] =>
    'Segmenter' in Intl
        ? [...new Intl.Segmenter('ja', { granularity }).segment(text)].map(({ segment }) => segment)
        : granularity === 'word'
          ? [text]
          : Array.from(text);

/** Of the heaviest weight, a little generous: a letter wider than this is cut at the edge of the picture. */
function charWidth(char: string): number {
    if (!/^[\x20-\x7e]$/.test(char)) {
        return 1;
    }

    return /[mwMW@%]/.test(char) ? 1.05 : /[A-Z&]/.test(char) ? 0.8 : 0.65;
}

/** In widths of one Japanese character. */
export function emWidth(text: string): number {
    return pieces(text, 'grapheme').reduce((sum, char) => sum + charWidth(char), 0);
}

/** The widest a line may be before it is split. */
const ONE_LINE_EM = 6;

/** Marks, and kana that end a word: segmenters cut おつかれ into おつか and れ. */
const NO_LINE_START = /^(?:[\p{P}ーぁぃぅぇぉっゃゅょァィゥェォッャュョんン]|れ(?!ん))/u;

/** One line, or two as even as the words allow; a mark such as ！ or ー never opens the second. */
export function stickerLines(words: string): string[] {
    if (emWidth(words) <= ONE_LINE_EM) {
        return [words];
    }
    const parts = pieces(words, 'word');
    let best: { width: number; lines: string[] } | null = null;
    for (let cut = 1; cut < parts.length; cut++) {
        const lines = [parts.slice(0, cut).join('').trim(), parts.slice(cut).join('').trim()] as const;
        if (lines[0] === '' || lines[1] === '' || NO_LINE_START.test(lines[1])) {
            continue;
        }
        const width = Math.max(emWidth(lines[0]), emWidth(lines[1]));
        if (best === null || width < best.width) {
            best = { width, lines: [...lines] };
        }
    }

    return best?.lines ?? [words];
}
