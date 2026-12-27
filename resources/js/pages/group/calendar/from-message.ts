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

    const offered = read.repeats === null && read.start > today && exact && near && !OFF.test(words);

    return {
        draft: { ...draftOf(read.start), title: offered ? titleIn(words, read.title) : '', end: read.end ?? (read.overnight ? addDays(read.start, 1) : read.start), time: read.time, endTime: read.endTime, repeats: read.repeats },
        offered,
    };
}

/** Longer than a name of something planned. */
const NAME = 24;
/** Ends as a noun is written, with no mark in it that a sentence has. */
const NOUN = /^(?=[\p{L}\p{N}])(?:(?![。、,.!?:;→\n]).)*(?:[\p{Script=Han}\p{Script=Katakana}ー]|打ち合わせ|待ち合わせ|祭り)$/u;
/** Nouns that answer and do not name. */
const ANSWER = /(?:了解|承知|大丈夫|変更|確認|希望|可能|不可|賛成|無理|欠席|遅刻|出席|決定|確定|未定|微妙|満席|予約済み?|完了|ダメ|OK|オッケー|サンキュー|予定|仕事中|たい人)$|^(?:\d+人|全員|参加|予定|以降|以前|前後|頃)$/;

/**
 * "1/16 12時 歯医者" names what is planned: a noun set apart after the day and time, with nothing before them. Anything
 * else names nothing, and the member writes it: a part of a sentence would be saved unread.
 */
function titleIn(words: string, left: string): string {
    const said = words.trim();
    if (!said.endsWith(left)) {
        return '';
    }
    const before = said.charAt(said.length - left.length - 1);
    // 12時に集合
    const name = /[時分半\d]/.test(before) && left.startsWith('に') ? left.slice(1) : /\s/.test(before) ? left : '';

    return name.length <= NAME && NOUN.test(name) && !ANSWER.test(name) ? name : '';
}

const draftOf = (day: string): EntryDraft => ({ title: '', start: day, end: day, time: null, endTime: null, place: null, note: null, repeats: null, until: null, color: null });
