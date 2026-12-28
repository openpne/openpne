import { plain } from '../calendar/read-line.ts';
import { readTodo } from './read-todo.ts';

const WEEKDAY = '(?:(?:今|来|再来)週の?\\s*)?[日月火水木金土]曜日?';
const DAY = `(?:(?:\\d{4}\\s*[年/]\\s*)?\\d{1,2}\\s*(?:月|/)\\s*\\d{1,2}\\s*日?|(?<![\\d月]\\s*)\\d{1,2}日|${WEEKDAY}|今日|明日|あした|明後日|あさって)`;
/** 1/9までに, 金曜までに, "by 1/9". まで alone is as often how long something lasts: 1/5まで冬休み. A half or a third in English is an amount more often than a day. */
const ASKED = new RegExp(`(${DAY}(?:\\s*[(][日月火水木金土](?:曜日?)?[)])?)\\s*までに(?![」』])[、,]?\\s*|\\bby\\s+(?!1/[234]\\b|2/3\\b|3/4\\b)((?:\\d{4}/)?\\d{1,2}/\\d{1,2})(?![\\d/])[,.]?`, 'gi');
/** Called off, not possible, or done already. */
const OFF = /中止|延期|キャンセル|無理|できな|出来な|難し|間に合わ|cancel|postpone|cannot|\bnot\b|n['’]t\b|(?:ました|でした|済み?|終わった|完了)(?:よ|ね)*[\s。.!！]*$/i;
const PLEASE = /[\s、,を]*(?:どうぞ)?(?:よろしく)?(?:お願い|おねがい)(?:でき(?:ます|る)か|し(?:たい|ます)|致します|いたします)?(?:です)?[\s。．.!！?？〜ー🙏🙇]*$/u;
/** Longer than a name of something to do. */
const NAME = 60;
/** Reading on would cost every row of the talk. */
const READ = 200;

/**
 * What a talk message asks for, read as of the day it was written: the to-do's name where one line says it, and its day.
 * `offered` is for a day still ahead that it must be done by. Another day in the message, as that of the party to be answered for, stays in the name.
 */
export function askedIn(body: string, written: string, today: string): { title: string; due: string | null; offered: boolean } {
    const lines = body
        .replace(/https?:\/\/\S+/g, ' ')
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');
    const days = (line: string) => (line.length > READ ? [] : [...plain(line).matchAll(ASKED)]);
    const asking = lines.filter((line) => days(line).length > 0);
    const line = asking.length === 1 ? asking[0]! : asking.length === 0 && lines.length === 1 ? lines[0]! : null;
    if (line === null || line.length > READ || OFF.test(line) || days(line).length > 1) {
        // The message stands above the form for the member to pick from.
        return { title: '', due: null, offered: false };
    }
    const [found] = days(line);
    const read = found === undefined ? null : readTodo(found[1] ?? found[2]!, written).due;
    const due = read !== null && read >= today ? read : null;
    const said = found === undefined ? line : `${line.slice(0, found.index)}${line.slice(found.index + found[0].length)}`;
    // What the day leaves behind: brackets around it, two spaces, 出欠は.
    const title = said.replace(/[(（]\s*[)）]/g, '').replace(/ {2,}/g, ' ').replace(PLEASE, '').replace(/(?<=[^\sは])(?:は|を)$/u, '').trim();

    return { title: title.length <= NAME ? title : '', due, offered: due !== null };
}
