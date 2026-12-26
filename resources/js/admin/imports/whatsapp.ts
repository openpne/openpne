import { baseName, type Entry } from './archive.ts';
import type { Conversation, SourceFile, SourceMessage } from './types.ts';

/*
 * "Export chat": `[2026/01/04 21:41:05] 花子: 本文` from an iPhone, `2026/01/04, 21:41 - 花子: 本文` from Android, in the date
 * format of the phone. With media, a ZIP that holds the files the lines name.
 */

const MARKS = /[\u200E\u200F\u202A-\u202E]/g;
const LINE = /^\[?(\d{1,4})[-/.]\s?(\d{1,2})[-/.]\s?(\d{1,4})\.?,?\s+(?:(午前|午後)\s?)?(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?(?:[\s\u202F]?([ap])\.?\s?m\.?)?\]?(?:\s-)?\s(.*)$/i;
/** An iPhone's `<attached: 00000012-PHOTO.jpg>`, after the words sent with it where there are some. */
const ATTACHED = /^(.*?)\s?<[^<>:：]+[:：]\s?([^<>]+\.\w{2,5})>$/;
/** Android's `IMG-20260104-WA0001.jpg (file attached)`. */
const ATTACHED_ON_ANDROID = /^()(\S.*\.\w{2,5})\s[(（][^()（）]+[)）]$/;
/** An iPhone puts its own words under a name too, with this mark before them, as it does before a file. */
const NOTICE = /^[^:]*\d[:.]\d[^\]]*\][^:]+: \u200E(?!<)(?!.*omitted$)/;
const EDITED = /\s?<(?:This message was edited|このメッセージは編集されました)\.?>$/;
const OMITTED = /^<[^<>]*(?:omitted|omitido|含まれて|省略)[^<>]*>$|^(?:image|video|audio|sticker|GIF|document) omitted$|^(?:画像|動画|音声|ステッカー|スタンプ|GIF|文書)は?(?:省略|含まれ)/i;

export const isWhatsApp = (text: string): boolean =>
    text
        .slice(0, 4000)
        .split(/\r?\n/)
        .slice(0, 5)
        .some((line) => LINE.test(line.replace(MARKS, '')));

export function readWhatsApp(text: string, title: string, entries: Entry[]): Conversation {
    const rows: { numbers: [number, number, number]; time: string; second: string | null; rest: string; notice: boolean }[] = [];
    for (const line of text.split(/\r\n|\r|\n/)) {
        const found = LINE.exec(line.replace(MARKS, ''));
        if (found) {
            const [, a, b, c, japanese, hour, minute, second, half, rest] = found;
            const late = japanese === '午後' || half?.toLowerCase() === 'p';
            const early = japanese === '午前' || half?.toLowerCase() === 'a';
            const hours = (Number(hour) % (late || early ? 12 : 24)) + (late ? 12 : 0);
            rows.push({ numbers: [Number(a), Number(b), Number(c)], time: `${String(hours).padStart(2, '0')}:${minute}`, second: second ?? null, rest: rest!, notice: NOTICE.test(line) });
        } else if (rows.length > 0) {
            rows.at(-1)!.rest += `\n${line.replace(MARKS, '')}`;
        }
    }
    // Which comes first is the phone's choice: a number over 12 anywhere is a day.
    const monthFirst = rows.some(({ numbers }) => numbers[0] <= 31 && numbers[1] > 12);
    const held = new Map(entries.map((entry) => [baseName(entry.path), entry]));

    const messages: SourceMessage[] = [];
    const inMinute = new Map<string, number>();
    const same = new Map<string, number>();
    let notices = 0;
    let left = 0;
    for (const { numbers, time, second, rest, notice } of rows) {
        const colon = rest.indexOf(': ');
        const day = dayOf(numbers, monthFirst);
        if (colon < 1 || day === null || notice) {
            notices++;
            continue;
        }
        const name = rest.slice(0, colon);
        const [first = '', ...more] = rest.slice(colon + 2).trimEnd().replace(EDITED, '').split('\n');
        const attached = ATTACHED.exec(first.trim()) ?? ATTACHED_ON_ANDROID.exec(first.trim());
        const file = attached ? held.get(attached[2]!.trim()) : undefined;
        const files: SourceFile[] = file ? [{ name: baseName(file.path), size: file.size, read: file.read }] : [];
        left += !file && (attached || OMITTED.test(first)) ? 1 : 0;
        const body = (file ? [attached![1]!, ...more] : [first, ...more]).join('\n').trim();
        const minute = `${day}T${time}`;
        const nth = inMinute.get(minute) ?? 0;
        inMinute.set(minute, nth + 1);
        const words = `${minute}\n${second}\n${name}\n${rest.slice(colon)}`.slice(0, 450);
        const again = same.get(words) ?? 0;
        same.set(words, again + 1);
        messages.push({
            key: `${words}\n${again}`,
            at: `${minute}:${second ?? String(Math.min(nth, 59)).padStart(2, '0')}`,
            // A number where the phone knew no name; one person has the same everywhere.
            author: { key: name.slice(0, 500), name: name.slice(0, 255) },
            body,
            files,
        });
    }

    return { source: 'whatsapp', key: title, name: title, reach: 'open', messages, left: { ...(notices > 0 && { notices }), ...(left > 0 && { pictures: left }) } };
}

/** `WhatsApp Chat - 花見の会.zip`, `WhatsApp Chat with 花見の会.txt`; the text inside a ZIP is only `_chat.txt`. */
export const whatsAppTitle = (fileName: string): string =>
    fileName
        .replace(/\.(zip|txt)$/i, '')
        .replace(/^WhatsApp\s?(?:Chat|チャット)?\s*(?:-|with|with the)\s*/i, '')
        .replace(/^「(.+)」.*$/, '$1')
        .trim() || 'WhatsApp';

function dayOf([a, b, c]: [number, number, number], monthFirst: boolean): string | null {
    const [year, month, day] = a > 31 ? [a, b, c] : monthFirst ? [c, a, b] : [c, b, a];
    const at = new Date(Date.UTC(year < 100 ? 2000 + year : year, month - 1, day));

    return at.getUTCMonth() === month - 1 && at.getUTCDate() === day ? at.toISOString().slice(0, 10) : null;
}
