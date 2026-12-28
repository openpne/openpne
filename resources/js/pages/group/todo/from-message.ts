import { readTodo } from './read-todo.ts';

/** 1/9までに, 金曜までに, "by 1/9". まで alone is as often how long something lasts: 1/5まで冬休み. */
const ASKED = /(?:\d\s*日?|曜日?|明日|あした|明後日|あさって|[)）])\s*までに(?![」』])|\bby\s+\d{1,4}\s*\//gi;
/** Called off, or said not to be possible. */
const OFF = /中止|延期|キャンセル|無理|できな|出来な|難し|間に合わ|cancel|postpone|can't|cannot/i;
const PLEASE = /[\s、,を]*(?:どうぞ)?(?:よろしく)?(?:お願い|おねがい)(?:でき(?:ます|る)か|し(?:たい|ます)|致します|いたします)?(?:です)?[\s。．.!！?？〜ー🙏🙇]*$/u;
/** Longer than a name of something to do. */
const NAME = 60;
/** Reading on would cost every row of the talk. */
const READ = 200;

/**
 * What a talk message asks for, read as of the day it was written: the to-do's name where one line says it, and its day.
 * `offered` is for a day still ahead that it must be done by.
 */
export function askedIn(body: string, written: string, today: string): { title: string; due: string | null; offered: boolean } {
    const lines = body
        .replace(/https?:\/\/\S+/g, ' ')
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');
    const asking = lines.filter((line) => line.length <= READ && line.search(ASKED) !== -1);
    const line = lines.length === 1 ? lines[0]! : asking.length === 1 ? asking[0]! : null;
    if (line === null || line.length > READ || OFF.test(line) || (line.match(ASKED)?.length ?? 0) > 1) {
        // The message stands above the form for the member to pick from.
        return { title: '', due: null, offered: false };
    }
    const read = readTodo(line, written);
    const due = read.due !== null && read.due >= today ? read.due : null;
    // Out of the middle of a sentence the day leaves a gap: 会場は1/9までに予約.
    const left = /\s/.test(line) ? read.title : read.title.replace(/\s/g, '');
    const title = left.replace(PLEASE, '').trim();

    return { title: title.length <= NAME ? title : '', due, offered: due !== null && asking.length === 1 };
}
