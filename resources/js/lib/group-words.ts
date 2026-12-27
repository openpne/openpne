import type { GridImage } from '@/components/image-grid';
import type { MemberRef } from '@/pages/community/types';

export interface FirstSaid {
    id: number;
    at: string;
    author: MemberRef | null;
    excerpt: string;
    picture: GridImage | null;
}

export interface GroupWord {
    id: number;
    word: string;
    meaning: string;
    /** When it was first said, or written down where the message is gone. */
    since: string;
    first: FirstSaid | null;
    /** Whether it is older here than the reader, who was not there to learn it. */
    before: boolean;
}

export type WordSegment<W> = { word: W; text: string } | { word: null; text: string };

const KATAKANA = /[\u30a1-\u30faー]/;
const LATIN = /[A-Za-z0-9\uff10-\uff19\uff21-\uff3a\uff41-\uff5a]/;

/** 「ケン」 is not said in 「ケンカ」, nor "art" in "start": a run of one of these is one word. Kanji and hiragana give no such sign. */
function goesOn(inside: string, outside: string): boolean {
    return [KATAKANA, LATIN].some((kind) => kind.test(inside) && kind.test(outside));
}

/** Cuts a text at the words said in it. Where two begin at one place, the longer is meant. */
export function splitWords<W extends { word: string }>(text: string, words: readonly W[]): WordSegment<W>[] {
    const segments: WordSegment<W>[] = [];
    let plain = 0;
    let at = 0;
    while (at < text.length) {
        let found: W | null = null;
        for (const word of words) {
            const end = at + word.word.length;
            if (word.word.length > (found?.word.length ?? 0) && text.startsWith(word.word, at) && !goesOn(text[at]!, text[at - 1] ?? '') && !goesOn(text[end - 1]!, text[end] ?? '')) {
                found = word;
            }
        }
        if (found === null) {
            at += 1;
            continue;
        }
        if (at > plain) {
            segments.push({ word: null, text: text.slice(plain, at) });
        }
        segments.push({ word: found, text: found.word });
        at += found.word.length;
        plain = at;
    }
    if (plain < text.length) {
        segments.push({ word: null, text: text.slice(plain) });
    }

    return segments;
}

/** The words said in a text, each once. */
export function wordsIn<W extends { word: string }>(text: string, words: readonly W[]): W[] {
    return [...new Set(splitWords(text, words).flatMap(({ word }) => (word === null ? [] : [word])))];
}

/**
 * Prototype only: how a word shows itself in the talk.
 * `newcomer` marks, once a day, what is older in the group than its reader; `every` marks it wherever it is said, `daily` where a day says it first, `picked` nowhere until a message or a stretch of text is
 * chosen, `page` never.
 */
export type WordsLook = 'newcomer' | 'every' | 'daily' | 'picked' | 'page';
const LOOKS: readonly WordsLook[] = ['newcomer', 'every', 'daily', 'picked', 'page'];
const KEPT = 'proto-words-look';

export function wordsLook(): WordsLook {
    const asked = new URLSearchParams(window.location.search).get('words') ?? window.localStorage.getItem(KEPT);
    const look = LOOKS.find((one) => one === asked) ?? 'newcomer';
    window.localStorage.setItem(KEPT, look);

    return look;
}
