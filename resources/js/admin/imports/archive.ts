import { UnreadableExport } from './types.ts';

/** One file of what was picked, a file inside a ZIP included. */
export interface Entry {
    path: string;
    size: number;
    read: () => Promise<Blob>;
}

const STORED = 0;
const DEFLATED = 8;
/** The longest comment a ZIP may end with, and the record before it. */
const TAIL = 65535 + 22;
const FULL = 0xffffffff;

/** Everything picked, with the ZIPs opened. Only their lists are read here, so a ZIP larger than memory opens too. */
export async function entriesOf(files: File[]): Promise<Entry[]> {
    const lists = await Promise.all(files.map(async (file) => ((await isZip(file)) ? zipEntries(file) : [plain(file)])));

    return lists.flat().filter(({ path }) => !/(^|\/)(__MACOSX\/|\.DS_Store$|Thumbs\.db$)/.test(path));
}

const plain = (file: File): Entry => ({ path: file.webkitRelativePath || file.name, size: file.size, read: () => Promise.resolve(file) });

async function view(file: Blob, from: number, to: number): Promise<DataView<ArrayBuffer>> {
    return new DataView(await file.slice(from, to).arrayBuffer());
}

async function isZip(file: Blob): Promise<boolean> {
    // By its head alone, but not an Office file, which is a ZIP somebody attached.
    return file.size > 22 && !/\.(docx|xlsx|pptx|epub|jar|apk)$/i.test((file as File).name) && (await view(file, 0, 4)).getUint32(0, true) === 0x04034b50;
}

async function zipEntries(file: File): Promise<Entry[]> {
    const from = Math.max(0, file.size - TAIL);
    const tail = await view(file, from, file.size);
    let end = tail.byteLength - 22;
    while (end >= 0 && tail.getUint32(end, true) !== 0x06054b50) {
        end--;
    }
    if (end < 0) {
        throw new UnreadableExport(file.name);
    }
    let count = tail.getUint16(end + 10, true);
    let size = tail.getUint32(end + 12, true);
    let start = tail.getUint32(end + 16, true);
    if (count === 0xffff || size === FULL || start === FULL) {
        const locator = end >= 20 ? end - 20 : -1;
        if (locator < 0 || tail.getUint32(locator, true) !== 0x07064b50) {
            throw new UnreadableExport(file.name);
        }
        const at = Number(tail.getBigUint64(locator + 8, true));
        const record = await view(file, at, at + 56);
        if (record.byteLength < 56 || record.getUint32(0, true) !== 0x06064b50) {
            throw new UnreadableExport(file.name);
        }
        count = Number(record.getBigUint64(32, true));
        size = Number(record.getBigUint64(40, true));
        start = Number(record.getBigUint64(48, true));
    }

    const list = await view(file, start, start + size);
    const entries: Entry[] = [];
    for (let at = 0, n = 0; n < count; n++) {
        if (at + 46 > list.byteLength || list.getUint32(at, true) !== 0x02014b50) {
            throw new UnreadableExport(file.name);
        }
        const flags = list.getUint16(at + 8, true);
        const method = list.getUint16(at + 10, true);
        const nameLength = list.getUint16(at + 28, true);
        const extraLength = list.getUint16(at + 30, true);
        const sizes = wideSizes(list, at, at + 46 + nameLength, extraLength);
        const path = nameOf(new Uint8Array(list.buffer, at + 46, nameLength), (flags & 0x800) !== 0);
        at += 46 + nameLength + extraLength + list.getUint16(at + 32, true);
        if (!path.endsWith('/')) {
            entries.push({ path, size: sizes.whole, read: () => inflated(file, path, method, (flags & 1) !== 0, sizes) });
        }
    }

    return entries;
}

interface Sizes {
    whole: number;
    packed: number;
    offset: number;
}

/** The sizes and the place, from the ZIP64 field where the plain ones are full. */
function wideSizes(list: DataView, at: number, extra: number, extraLength: number): Sizes {
    const sizes = { whole: list.getUint32(at + 24, true), packed: list.getUint32(at + 20, true), offset: list.getUint32(at + 42, true) };
    for (let field = extra; field + 4 <= extra + extraLength; field += 4 + list.getUint16(field + 2, true)) {
        if (list.getUint16(field, true) !== 1) {
            continue;
        }
        let value = field + 4;
        for (const name of ['whole', 'packed', 'offset'] as const) {
            if (sizes[name] === FULL && value + 8 <= extra + extraLength) {
                sizes[name] = Number(list.getBigUint64(value, true));
                value += 8;
            }
        }
    }

    return sizes;
}

/** A ZIP made on Windows in Japan can name its files in Shift_JIS without saying so. */
function nameOf(bytes: Uint8Array<ArrayBuffer>, utf8: boolean): string {
    return utf8 ? new TextDecoder().decode(bytes) : textOf(bytes);
}

/** UTF-8, UTF-16 with its mark, or else Shift_JIS, which Excel writes a CSV in on a Japanese Windows. */
export function textOf(bytes: Uint8Array<ArrayBuffer>): string {
    if (bytes[0] === 0xff && bytes[1] === 0xfe) {
        return new TextDecoder('utf-16le').decode(bytes);
    }
    if (bytes[0] === 0xfe && bytes[1] === 0xff) {
        return new TextDecoder('utf-16be').decode(bytes);
    }
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return new TextDecoder('shift_jis').decode(bytes);
    }
}

async function inflated(file: File, path: string, method: number, locked: boolean, { packed, offset }: Sizes): Promise<Blob> {
    const head = await view(file, offset, offset + 30);
    if (locked || (method !== STORED && method !== DEFLATED) || head.byteLength < 30 || head.getUint32(0, true) !== 0x04034b50) {
        throw new UnreadableExport(path);
    }
    const from = offset + 30 + head.getUint16(26, true) + head.getUint16(28, true);
    const body = file.slice(from, from + packed);

    return method === STORED ? body : new Response(body.stream().pipeThrough(new DecompressionStream('deflate-raw'))).blob();
}

export async function readText(entry: Entry): Promise<string> {
    return textOf(new Uint8Array(await (await entry.read()).arrayBuffer())).replace(/^\uFEFF/, '');
}

export const baseName = (path: string): string => path.slice(path.lastIndexOf('/') + 1);

const TYPES: Record<string, string> = {
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
    png: 'image/png',
    gif: 'image/gif',
    webp: 'image/webp',
    heic: 'image/heic',
    heif: 'image/heif',
    avif: 'image/avif',
};

/** By the name, as a ZIP tells no type. */
export const pictureType = (name: string): string | undefined => TYPES[name.slice(name.lastIndexOf('.') + 1).toLowerCase()];
