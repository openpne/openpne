import { readLine } from '../calendar/read-line.ts';

/** 1/9まで, 金曜までに, 明日までの: only right after a day, as 駅まで and 30まで are of the title. */
const UNTIL = /(\d[/-]\d{1,2}|日|曜|あした|あさって|[(（][日月火水木金土]曜?日?[)）])\s*まで(?:に|の)?[、,]?/;
const BY = /\bby\s+(?=\d{1,4}\s*\/)/i;

/** "1/9まで 会場の予約": the day it is due and the rest. What it does not know stays in the title, where the writer sees it. */
export function readTodo(line: string, today: string): { title: string; due: string | null } {
    const read = readLine(line.replace(UNTIL, '$1 ').replace(BY, ''), today);

    return read.start === null || read.time !== null || read.end !== null || read.repeats !== null ? { title: line.trim(), due: null } : { title: read.title, due: read.start };
}
