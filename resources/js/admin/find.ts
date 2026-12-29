import type { NavigationGroup } from '@/admin/admin-layout';
import type { ScreenRow } from '@/admin/components/screen-link';

/** App\Admin\Finder::index() */
export interface FinderIndex {
    /** Other words for a screen, by its address. */
    screens: Record<string, string>;
    places: { label: string; screen: string; within?: string; url: string; words: string }[];
    records: ScreenRow[];
}

export interface Hit {
    row: ScreenRow;
    /** Where it stands: the heading of a screen's row, the screen of a setting. */
    within: string | null;
}

/** One form for the letters a reader takes for the same: full and half width, capitals, hiragana and katakana. */
const fold = (text: string): string =>
    text
        .normalize('NFKC')
        .toLowerCase()
        .replace(/[ァ-ヶ]/g, (letter) => String.fromCharCode(letter.charCodeAt(0) - 0x60));

/** Letters that part their words with a space are read from the start of one: "ines" is not in "lines". */
const includes = (text: string, word: string): boolean => {
    for (let at = text.indexOf(word); at !== -1; at = text.indexOf(word, at + 1)) {
        if (!/^[a-z0-9]/.test(word) || !/[a-z0-9]/.test(text.charAt(at - 1))) {
            return true;
        }
    }

    return false;
};

/** The screens by their names, then by their other words; then the settings by their names, then by the text under them. */
export function find(text: string, rows: NavigationGroup[], index: FinderIndex | null): Hit[] {
    const words = fold(text).split(/\s+/).filter(Boolean);
    if (words.length === 0) {
        return [];
    }
    const holds = (...texts: (string | null | undefined)[]) => {
        const folded = fold(texts.filter(Boolean).join(' '));

        return words.every((word) => includes(folded, word));
    };
    const ranked: Record<0 | 1 | 2 | 3, Hit[]> = { 0: [], 1: [], 2: [], 3: [] };
    for (const group of rows) {
        for (const row of group.items) {
            const rank = holds(row.label) ? 0 : holds(row.label, group.label, index?.screens[row.url]) ? 1 : null;
            if (rank !== null) {
                ranked[rank].push({ row, within: group.label });
            }
        }
    }
    for (const { label, screen, within, url, words: help } of index?.places ?? []) {
        const own = fold(`${label} ${help}`);
        // The name of the screen alone would bring every setting on it.
        const rank = holds(label) ? 2 : words.some((word) => includes(own, word)) && holds(label, help, screen, within) ? 3 : null;
        if (rank !== null) {
            ranked[rank].push({ row: { label, url, inApp: true }, within: within ? `${screen} › ${within}` : screen });
        }
    }

    return [...ranked[0], ...ranked[1], ...ranked[2], ...ranked[3]];
}
