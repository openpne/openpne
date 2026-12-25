import { addDays } from './days.ts';
import { readLine } from './read-line.ts';
import type { EntryDraft } from './types.ts';

/** Past that a message is not an arrangement, and reading on costs every row of the talk. */
const READ = 400;

/**
 * What a talk message arranges, read as of the day it was written. `offered` is for a day ahead that comes
 * with a time or is written with its month: 明日 alone is in half of what people say.
 */
export function draftFrom(body: string, written: string, today: string): { draft: EntryDraft; offered: boolean } {
    const words = body.replace(/https?:\/\/\S+/g, ' ').slice(0, READ);
    const read = readLine(words, written);
    const start = read.start ?? today;
    const exact = read.time !== null || /\d\s*月\s*\d/.test(words.normalize('NFKC'));

    return {
        // No name is made up from it: a sentence of a talk seldom is one.
        draft: { title: '', start, end: read.end ?? (read.overnight ? addDays(start, 1) : start), time: read.time, endTime: read.endTime, place: null, note: null },
        offered: read.start !== null && read.start >= today && exact,
    };
}
