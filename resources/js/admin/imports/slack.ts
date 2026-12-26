import { type Entry, readText } from './archive.ts';
import { groupBy } from './group-by.ts';
import type { Conversation, SourceFile, SourceMessage } from './types.ts';

/*
 * Slack's export: `users.json`, the lists of channels, and a folder for each with a file a day. Files are not in it, only
 * their addresses, each with a token that lasts until the export is deleted in Slack.
 */

interface SlackUser {
    id: string;
    name?: string;
    real_name?: string;
    profile?: { display_name?: string; real_name?: string };
}

interface SlackChannel {
    id: string;
    name?: string;
}

interface SlackFile {
    name?: string;
    title?: string;
    size?: number;
    mode?: string;
    url_private?: string;
    url_private_download?: string;
}

interface SlackMessage {
    type?: string;
    subtype?: string;
    ts?: string;
    thread_ts?: string;
    user?: string;
    username?: string;
    bot_id?: string;
    bot_profile?: { name?: string };
    user_profile?: { display_name?: string; real_name?: string; name?: string };
    text?: string;
    attachments?: { fallback?: string; text?: string }[];
    files?: (SlackFile | null)[];
    file?: SlackFile;
    reactions?: { count?: number }[];
}

/** Those with a subtype that are somebody's words. The rest tell of the channel: who joined, a new topic. */
const WORDS = new Set(['file_share', 'me_message', 'thread_broadcast', 'reply_broadcast', 'bot_message']);

export const isSlack = (entries: Entry[]): boolean => slackRoot(entries) !== null;

/** The folder `users.json` and `channels.json` stand in, as unpacking may have put one around them. */
function slackRoot(entries: Entry[]): string | null {
    const users = entries.find(({ path }) => /(^|\/)users\.json$/.test(path));
    const root = users?.path.slice(0, -'users.json'.length);

    return root !== undefined && entries.some(({ path }) => path === `${root}channels.json` || path === `${root}groups.json`) ? root : null;
}

export async function readSlack(entries: Entry[]): Promise<{ conversations: Conversation[]; directs: number }> {
    const root = slackRoot(entries)!;
    const at = new Map(entries.map((entry) => [entry.path, entry]));
    const list = async <Row>(name: string): Promise<Row[]> => {
        const entry = at.get(root + name);
        const rows: unknown = entry ? JSON.parse(await readText(entry)) : [];

        return Array.isArray(rows) ? (rows as Row[]) : [];
    };
    const names = new Map((await list<SlackUser>('users.json')).map((user) => [user.id, nameOf(user)]));
    const open = await list<SlackChannel>('channels.json');
    const closed = await list<SlackChannel>('groups.json');
    const channelNames = new Map([...open, ...closed].map(({ id, name }) => [id, name ?? id]));

    const days = groupBy(
        entries.filter(({ path }) => path.startsWith(root) && path.endsWith('.json')),
        ({ path }) => path.slice(root.length, Math.max(root.length, path.lastIndexOf('/'))),
    );
    const conversations: Conversation[] = [];
    for (const [channels, reach] of [[open, 'open'], [closed, 'private']] as const) {
        for (const channel of channels) {
            const files = days.get(channel.name ?? '') ?? days.get(channel.id) ?? [];
            conversations.push(await readChannel(channel, reach, files, names, channelNames));
        }
    }

    return { conversations, directs: (await list('dms.json')).length + (await list('mpims.json')).length };
}

const nameOf = (user: SlackUser): string => user.profile?.display_name || user.profile?.real_name || user.real_name || user.name || user.id;

async function readChannel(channel: SlackChannel, reach: 'open' | 'private', files: Entry[], names: Map<string, string>, channels: Map<string, string>): Promise<Conversation> {
    const messages: SourceMessage[] = [];
    let notices = 0;
    let reactions = 0;
    for (const file of files) {
        const rows: unknown = JSON.parse(await readText(file));
        for (const row of Array.isArray(rows) ? (rows as SlackMessage[]) : []) {
            if (row.ts === undefined || (row.type ?? 'message') !== 'message' || (row.subtype !== undefined && !WORDS.has(row.subtype))) {
                notices++;
                continue;
            }
            const message = readMessage(row, row.ts, names, channels);
            if (message.body === '' && message.files.length === 0) {
                notices++;
                continue;
            }
            reactions += (row.reactions ?? []).reduce((sum, { count = 1 }) => sum + count, 0);
            messages.push(message);
        }
    }
    // By the whole stamp: two in one second are told apart by its fraction.
    messages.sort((a, b) => (a.key.length === b.key.length ? (a.key < b.key ? -1 : a.key > b.key ? 1 : 0) : Number(a.key) - Number(b.key)));

    return {
        source: 'slack',
        key: channel.id,
        name: channel.name ?? channel.id,
        reach,
        messages,
        left: { ...(notices > 0 && { notices }), ...(reactions > 0 && { reactions }) },
    };
}

function readMessage(row: SlackMessage, ts: string, names: Map<string, string>, channels: Map<string, string>): SourceMessage {
    const id = row.user ?? row.bot_id ?? row.username ?? '?';
    const profile = row.user_profile;
    const name = names.get(id) || row.username || profile?.display_name || profile?.real_name || profile?.name || row.bot_profile?.name || (row.user === undefined ? 'Slack' : id);
    const files = [...(row.files ?? []), row.file].filter((file): file is SlackFile => file != null);
    const text = row.text || (row.attachments ?? []).map(({ text, fallback }) => text || fallback || '').filter(Boolean).join('\n');
    const held = files.flatMap((file): SourceFile[] => {
        const url = file.url_private_download ?? file.url_private;

        return url === undefined ? [] : [{ name: file.name ?? file.title ?? 'file', url, size: file.size ?? 0 }];
    });
    // One deleted in Slack, or older than a free workspace shows.
    const gone = files.length > held.length ? '[ファイル]' : '';

    return {
        key: ts,
        at: new Date(Math.floor(Number(ts)) * 1000).toISOString(),
        author: { key: id, name: name.slice(0, 255) },
        body: [slackText(text, names, channels), gone].filter(Boolean).join('\n'),
        ...(row.thread_ts !== undefined && row.thread_ts !== ts && { replyTo: row.thread_ts }),
        files: held,
    };
}

/** The common ones; the others stay as `:name:`. */
const EMOJI: Record<string, string> = {
    '+1': '👍', thumbsup: '👍', '-1': '👎', thumbsdown: '👎', smile: '😄', smiley: '😃', grinning: '😀', grin: '😁', laughing: '😆', satisfied: '😆', joy: '😂', rolling_on_the_floor_laughing: '🤣',
    sweat_smile: '😅', wink: '😉', blush: '😊', slightly_smiling_face: '🙂', upside_down_face: '🙃', relaxed: '☺️', yum: '😋', sunglasses: '😎', heart_eyes: '😍', kissing_heart: '😘', thinking_face: '🤔',
    neutral_face: '😐', expressionless: '😑', sweat: '😓', pensive: '😔', confused: '😕', disappointed: '😞', cry: '😢', sob: '😭', scream: '😱', angry: '😠', rage: '😡', sleeping: '😴', sleepy: '😪', mask: '😷',
    hugging_face: '🤗', partying_face: '🥳', smiling_face_with_tear: '🥲', pleading_face: '🥺', bow: '🙇', pray: '🙏', clap: '👏', raised_hands: '🙌', wave: '👋', ok_hand: '👌', muscle: '💪', point_up: '☝️',
    point_right: '👉', point_left: '👈', point_down: '👇', eyes: '👀', heart: '❤️', broken_heart: '💔', two_hearts: '💕', sparkling_heart: '💖', fire: '🔥', star: '⭐', star2: '🌟', sparkles: '✨', zap: '⚡',
    tada: '🎉', confetti_ball: '🎊', gift: '🎁', birthday: '🎂', cake: '🍰', beer: '🍺', beers: '🍻', coffee: '☕', sushi: '🍣', ramen: '🍜', rice_ball: '🍙', cherry_blossom: '🌸', sunny: '☀️', umbrella: '☔',
    snowman: '⛄', rainbow: '🌈', dog: '🐶', cat: '🐱', white_check_mark: '✅', heavy_check_mark: '✔️', x: '❌', o: '⭕', warning: '⚠️', exclamation: '❗', question: '❓', bulb: '💡', memo: '📝', pencil: '📝',
    calendar: '📆', camera: '📷', phone: '☎️', email: '📧', link: '🔗', lock: '🔒', bell: '🔔', loudspeaker: '📢', mega: '📣', rocket: '🚀', car: '🚗', train: '🚋', airplane: '✈️', house: '🏠', trophy: '🏆', soccer: '⚽',
    '100': '💯', arrow_right: '➡️', arrow_left: '⬅️', arrow_up: '⬆️', arrow_down: '⬇️', new: '🆕', ok: '🆗', sos: '🆘', jp: '🇯🇵',
};

/** Slack's marks as plain text: `<@U1>`, `<#C1|name>`, `<https://…|words>`, `&lt;`. */
export function slackText(text: string, names: Map<string, string>, channels: Map<string, string>): string {
    return text
        .replace(/<([^<>\n]+)>/g, (whole, inner: string) => {
            const [target = '', label] = inner.split('|', 2);
            if (target.startsWith('@')) {
                return `@${names.get(target.slice(1)) ?? label ?? target.slice(1)}`;
            }
            if (target.startsWith('#')) {
                return `#${label || channels.get(target.slice(1)) || target.slice(1)}`;
            }
            if (target.startsWith('!')) {
                return label ?? `@${target.slice(1).split('^', 1)[0]}`;
            }
            if (/^(https?|mailto|tel):/.test(target)) {
                const plain = target.replace(/^(mailto|tel):/, '');

                return label === undefined || label === plain || target.endsWith(`//${label}`) ? plain : `${label} ( ${plain} )`;
            }

            return whole;
        })
        .replace(/:([a-z0-9_+-]+):(?::skin-tone-\d:)?/g, (whole, name: string) => (Object.hasOwn(EMOJI, name) ? EMOJI[name]! : whole))
        .replaceAll('&lt;', '<')
        .replaceAll('&gt;', '>')
        .replaceAll('&amp;', '&')
        .trim();
}
