import { baseName, entriesOf, type Entry, pictureType, readText } from './archive.ts';
import { readDiscord } from './discord.ts';
import { groupBy } from './group-by.ts';
import { isLine, readLine } from './line.ts';
import { isSlack, readSlack } from './slack.ts';
import { isTable, readTable } from './table.ts';
import type { Conversation, Reading, SourceFile } from './types.ts';
import { isWhatsApp, readWhatsApp, whatsAppTitle } from './whatsapp.ts';

/** Pictures of an album in one message. */
const ALBUM_PAGE = 20;

/** Tells by what is in them which service the picked files are from, and reads the conversations out of them. */
export async function readExport(files: File[]): Promise<Reading> {
    const entries = await entriesOf(files);
    if (isSlack(entries)) {
        const { conversations, directs } = await readSlack(entries);

        return { conversations: conversations.filter(said), directs, unread: [] };
    }

    const found: Conversation[] = [];
    const unread: string[] = [];
    for (const entry of entries) {
        const read = await readOne(entry, entries, files);
        found.push(...read);
        if (read.length === 0 && /\.(txt|json|csv|tsv|html?)$/i.test(entry.path)) {
            unread.push(baseName(entry.path));
        }
    }
    const conversations = merged(found).filter(said);

    return { conversations: withAlbums(conversations, entries), directs: 0, unread };
}

const said = ({ messages }: Conversation): boolean => messages.length > 0;

async function readOne(entry: Entry, entries: Entry[], files: File[]): Promise<Conversation[]> {
    if (/\.json$/i.test(entry.path)) {
        const read = await readDiscord(entry, entries);

        return read === null ? [] : [read];
    }
    if (!/\.(txt|csv|tsv)$/i.test(entry.path)) {
        return [];
    }
    const text = await readText(entry);
    const name = baseName(entry.path);
    if (isLine(text)) {
        return [readLine(text, name)];
    }
    if (isWhatsApp(text)) {
        const zip = files.length === 1 ? files[0]!.name : name;

        return [readWhatsApp(text, whatsAppTitle(name === '_chat.txt' ? zip : name), entries)];
    }

    return isTable(text) ? readTable(text, name, entries) : [];
}

/** One channel can come in several files, and one talk can be exported twice. */
function merged(conversations: Conversation[]): Conversation[] {
    return [...groupBy(conversations, ({ source, key }) => `${source}\n${key}`).values()].map((parts) => {
        const [first, ...more] = parts as [Conversation, ...Conversation[]];
        if (more.length === 0) {
            return first;
        }
        const messages = [...new Map(parts.flatMap((part) => part.messages.map((message) => [message.key, message]))).values()];
        const left: Conversation['left'] = {};
        for (const [what, n] of parts.flatMap((part) => Object.entries(part.left) as [keyof typeof left, number][])) {
            left[what] = (left[what] ?? 0) + n;
        }

        return { ...first, messages: messages.sort((a, b) => Date.parse(a.at) - Date.parse(b.at)), left };
    });
}

/**
 * LINE's text holds no picture, and one saved from LINE does not say when it was sent. Those picked beside the text of a
 * single talk go to its end, by the album their names give.
 */
function withAlbums(conversations: Conversation[], entries: Entry[]): Conversation[] {
    const [only] = conversations;
    const pictures = entries.filter(({ path }) => pictureType(path) !== undefined);
    if (conversations.length !== 1 || only!.source !== 'line' || pictures.length === 0) {
        return conversations;
    }
    const inOrder = new Intl.Collator('ja', { numeric: true });
    const albums = groupBy([...pictures].sort((a, b) => inOrder.compare(a.path, b.path)), ({ path }) => /^LINE_ALBUM_(.+)_\d{6}_\d+\.\w+$/.exec(baseName(path))?.[1] ?? '');
    const at = only!.messages.at(-1)!.at;
    const added = [...albums].flatMap(([album, files]) =>
        Array.from({ length: Math.ceil(files.length / ALBUM_PAGE) }, (_, page) => {
            const part = files.slice(page * ALBUM_PAGE, (page + 1) * ALBUM_PAGE).map(({ path, size, read }): SourceFile => ({ name: baseName(path), size, read }));

            return {
                // By the names, so that an album picked again is passed over and a new one is not.
                key: `album\n${album}\n${part[0]!.name}\n${part.length}`.slice(0, 500),
                at,
                author: { key: `${only!.key}\nalbum`.slice(0, 500), name: 'LINE' },
                body: album === '' ? '' : `アルバム「${album}」`,
                files: part,
                album: true as const,
            };
        }),
    );

    return [{ ...only!, messages: [...only!.messages, ...added] }];
}
