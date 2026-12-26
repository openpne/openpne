import { baseName, type Entry, readText } from './archive.ts';
import type { Conversation, SourceFile, SourceMessage } from './types.ts';

/*
 * The JSON of DiscordChatExporter, one file or more a channel. Discord itself exports only what one person wrote. With the
 * exporter's "download assets" the files stand beside it; otherwise they are links that Discord lets lapse within a day or so.
 */

interface DiscordExport {
    guild: { id: string; name: string };
    channel: { id: string; type: string; category?: string | null; name: string };
    messages: DiscordMessage[];
}

interface DiscordMessage {
    id: string;
    type: string;
    timestamp: string;
    content: string;
    author: { id: string; name: string; nickname?: string | null };
    attachments?: { url: string; fileName: string; fileSizeBytes?: number }[];
    stickers?: { name: string }[];
    embeds?: { title?: string; description?: string }[];
    reactions?: { count?: number }[];
    reference?: { messageId?: string | null };
    forwardedMessage?: { content?: string; attachments?: DiscordMessage['attachments'] };
}

const WORDS = new Set(['Default', 'Reply', 'ChatInputCommand', 'ContextMenuCommand', '0', '19', '20', '23']);

export function isDiscord(json: unknown): json is DiscordExport {
    const it = json as Partial<DiscordExport> | null;

    return typeof it === 'object' && it !== null && typeof it.guild?.id === 'string' && typeof it.channel?.id === 'string' && Array.isArray(it.messages);
}

/** Null for a file of JSON that is not one of these. */
export async function readDiscord(entry: Entry, entries: Entry[]): Promise<Conversation | null> {
    let json: unknown;
    try {
        json = JSON.parse(await readText(entry));
    } catch {
        return null;
    }
    if (!isDiscord(json)) {
        return null;
    }
    const { channel } = json;
    const folder = entry.path.slice(0, entry.path.length - baseName(entry.path).length);
    const beside = new Map(entries.map((each) => [each.path, each]));
    const byName = new Map(entries.map((each) => [baseName(each.path), each]));
    // The exporter escapes the path as an address; a picked file has no folder to find it by.
    const local = (url: string) => {
        const path = decoded(url).replaceAll('\\', '/');

        return beside.get(folder + path) ?? byName.get(baseName(path));
    };

    let notices = 0;
    let reactions = 0;
    let lost = 0;
    const messages: SourceMessage[] = [];
    for (const row of json.messages) {
        if (!WORDS.has(row.type)) {
            notices++;
            continue;
        }
        const files: SourceFile[] = [];
        const missing: string[] = [];
        for (const { url, fileName, fileSizeBytes = 0 } of [...(row.attachments ?? []), ...(row.forwardedMessage?.attachments ?? [])]) {
            const held = /^https?:/.test(url) ? undefined : local(url);
            if (held) {
                files.push({ name: fileName, size: held.size, read: held.read });
            } else if (/^https:/.test(url)) {
                files.push({ name: fileName, size: fileSizeBytes, url });
            } else {
                missing.push(`[${fileName}]`);
            }
        }
        lost += missing.length;
        const words = row.content || row.forwardedMessage?.content || (row.embeds ?? []).map(({ title, description }) => [title, description].filter(Boolean).join('\n')).join('\n');
        const body = [words, ...(row.stickers ?? []).map(({ name }) => `[${name}]`), ...missing].filter(Boolean).join('\n');
        if (body === '' && files.length === 0) {
            notices++;
            continue;
        }
        reactions += (row.reactions ?? []).reduce((sum, { count = 1 }) => sum + count, 0);
        messages.push({
            key: row.id,
            at: row.timestamp,
            author: { key: row.author.id, name: (row.author.nickname || row.author.name).slice(0, 255) },
            body,
            ...(row.reference?.messageId && row.type !== 'Default' && { replyTo: row.reference.messageId }),
            files,
        });
    }

    return {
        source: 'discord',
        key: channel.id,
        name: channel.name,
        reach: /^Direct/.test(channel.type) || json.guild.id === '0' ? 'direct' : 'open',
        messages,
        left: { ...(notices > 0 && { notices }), ...(reactions > 0 && { reactions }), ...(lost > 0 && { files: lost }) },
    };
}

function decoded(url: string): string {
    try {
        return decodeURIComponent(url);
    } catch {
        return url;
    }
}
