export interface Labels {
    caption_ja: string;
    caption_en: string;
}

/** Where a paste goes: the option, its label, and what of that label stands around the selection. */
export interface PasteAt {
    index: number;
    name: keyof Labels;
    before: string;
    after: string;
}

/**
 * The rows of a pasted text, a tab parting the cells; null for a text that is one label. Two columns are the two
 * labels in the order of the form, whichever label they are pasted into.
 */
export function pastedRows(text: string, name: keyof Labels): Partial<Labels>[] | null {
    const cells = text
        .replace(/[\r\n]+$/, '')
        .split(/\r\n|\r|\n/)
        .map((line) => line.split('\t').map((cell) => cell.trim()));
    const columns = cells.some(([first]) => first !== '') ? cells : cells.map((row) => row.slice(row.findIndex((cell) => cell !== '')));
    const rows = columns.some((row) => row.slice(1).some((cell) => cell !== ''))
        ? columns.map(([first = '', ...rest]) => ({ caption_ja: first, caption_en: rest.filter((cell) => cell !== '').join(' ') }))
        : columns.map(([only = '']) => ({ [name]: only }));
    // A gap in a list of the English labels, which may be left out, is an option without one; elsewhere it is a blank line.
    const kept = name === 'caption_en' && !rows.some((row) => 'caption_ja' in row) ? rows : rows.filter((row) => Object.values(row).some((label) => label !== ''));

    return text.trim() !== '' && (kept.length > 1 || kept.some((row) => 'caption_ja' in row && 'caption_en' in row)) ? kept : null;
}

/**
 * Lays the rows from the place of the caret on, each in an option where those labels are empty, and otherwise in one of
 * its own. An option written already keeps its labels, and so what members have chosen, unless the whole label was selected.
 * Answers where the last row went, too.
 */
export function pasteLabels<Option extends Labels>(options: Option[], at: PasteAt, rows: Partial<Labels>[], create: (index: number) => Option): { options: Option[]; last: number } {
    const next = [...options];
    const replaces = at.before.trim() === '' && at.after.trim() === '';
    let place = at.index + (at.before.trim() === '' ? 0 : 1);
    let last = at.index;

    rows.forEach((row, index) => {
        const names = (Object.keys(row) as (keyof Labels)[]).filter((name) => row[name] !== '');
        const standing = next[place];
        const over = index === 0 && replaces && options[at.index]![at.name] !== '';
        if (standing !== undefined && (over || names.every((name) => standing[name] === ''))) {
            next[place] = { ...standing, ...Object.fromEntries(names.map((name) => [name, row[name]])) };
        } else if (names.length > 0) {
            next.splice(place, 0, { ...create(index), ...row });
        } else {
            return;
        }
        last = place++;
    });

    return { options: next, last };
}
