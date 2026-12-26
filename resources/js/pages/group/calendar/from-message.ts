import { addDays } from './days.ts';
import { readLine } from './read-line.ts';
import type { EntryDraft } from './types.ts';

/** Past that a message is not an arrangement, and reading on costs every row of the talk. */
const READ = 400;

/** A second day or time left in the words: which belongs to which is beyond rules. */
const ANOTHER = /\d\s*(?:月|\/|:)\s*\d|\d\s*(?:日(?!間|目)|時(?!間))|\d\s*[ap]m\b|[日月火水木金土]曜|今日|明日|あした|明後日|あさって|来週/i;
/** 2/3 of us, 1/2 cup */
const SHARE = /(?<![\d/])\d{1,2}\/\d{1,2}\s*(?:of|cups?)\b/i;
/** Called off, or said not to suit. */
const OFF = /中止|延期|キャンセル|無理|cancel|postpone/i;
/** A day with no year that is further off is more likely the one gone by: 10月20日に買った靴. */
const FAR = 183;

/**
 * What a talk message arranges, read as of the day it was written. `offered` is for one day after today that
 * comes with a time or is written with its month: 明日 alone is in half of what people say.
 */
export function draftFrom(body: string, written: string, today: string): { draft: EntryDraft; offered: boolean } {
    const words = body.replace(/https?:\/\/\S+/g, ' ').slice(0, READ).normalize('NFKC');
    const read = readLine(words, written);
    const several = ANOTHER.test(read.title) || SHARE.test(words);
    if (read.start === null || several) {
        // The message stands above the form for the member to pick from.
        return { draft: draftOf(today), offered: false };
    }
    const exact = read.time !== null || /\d\s*月\s*\d/.test(words);
    const near = read.start <= addDays(written, FAR) || /\d{4}\s*[年/]/.test(words);

    return {
        draft: { ...draftOf(read.start), title: titleIn(words, read.title), end: read.end ?? (read.overnight ? addDays(read.start, 1) : read.start), time: read.time, endTime: read.endTime, repeats: read.repeats },
        offered: read.repeats === null && read.start > today && exact && near && !OFF.test(words),
    };
}

/** Longer than a name of something planned. */
const NAME = 24;
/** Marks and endings of a sentence, which says something of the plan and does not name it. */
const SENTENCE = /[。．！!？?\n]|(?:です|ます|でした|ました|ません|だって|らしい|ください|下さい|[てたよね])$/;

/**
 * "1/16 12時 歯医者" names what is planned, once the day and time are out of it. A sentence of a talk seldom does,
 * so what is one, or closed over the gap they left, names nothing and the member writes the name.
 */
function titleIn(words: string, left: string): string {
    const name = left.replace(/^[にで]\s*/, '').replace(/\s*[はが]$/, '');

    return name.length <= NAME && words.includes(name) && !SENTENCE.test(name) ? name : '';
}


const draftOf = (day: string): EntryDraft => ({ title: '', start: day, end: day, time: null, endTime: null, place: null, note: null, repeats: null, until: null });
