import type { TalkMessage } from '../types';

/** A picture or a file of a chosen message, which the form fetches for the ones its author wants. */
export interface KeptAttachment {
    key: string;
    name: string;
    url: string;
    /** Null for a file that is not a picture. */
    thumbnailUrl: string | null;
}

export interface KeptMessage {
    /** Null for one who has withdrawn. */
    author: { id: number; name: string; isAi: boolean } | null;
    createdAt: string;
    body: string;
}

/** What was chosen in a talk, on its way to the form of a topic or a diary. */
export interface Kept {
    to: 'topic' | 'diary';
    groupId: number;
    membersOnly: boolean;
    fromId: number;
    toId: number;
    messages: KeptMessage[];
    attachments: KeptAttachment[];
    /** Chosen messages by others, which a diary does not take. */
    leftOut: number;
    /** Chosen messages that had been deleted by the time the draft was made. */
    gone: number;
}

/** Whether a message holds anything a topic or a diary can take: a sticker or a poll alone does not. */
export function keepable(message: TalkMessage): boolean {
    return words(message) !== '' || message.images.length > 0 || message.files.length > 0;
}

const words = (message: TalkMessage): string => (message.sticker !== null || message.stickerPicture !== null ? '' : message.body.trim());

/**
 * What others said goes to a topic of the same group alone, whose readers are the talk's own. A diary has readers
 * of its own, so it takes the words and pictures of its author and nobody else's.
 */
export function keepFor(to: Kept['to'], chosen: TalkMessage[], group: { id: number; membersOnly: boolean }, gone = 0): Kept {
    const taken = to === 'diary' ? chosen.filter((message) => message.isOwn) : chosen;

    return {
        to,
        groupId: group.id,
        membersOnly: group.membersOnly,
        fromId: taken[0]!.id,
        toId: taken.at(-1)!.id,
        messages: taken.map((message) => ({ author: message.author, createdAt: message.createdAt, body: words(message) })).filter((message) => message.body !== ''),
        attachments: taken.flatMap((message) => [
            ...message.images.map((image) => ({ key: `picture-${image.id}`, name: '', url: image.url, thumbnailUrl: image.thumbnailUrl })),
            ...message.files.map((file) => ({ key: `file-${file.id}`, name: file.name, url: file.url, thumbnailUrl: null })),
        ]),
        leftOut: chosen.length - taken.length,
        gone,
    };
}

/** Two files of one name get different ones, as each stands for itself in the form. A picture has none of its own. */
export function named(items: KeptAttachment[], pictureName: (number: number) => string): KeptAttachment[] {
    const taken = new Set<string>();

    return items.map((item, at) => {
        const [, stem, extension] = /^(.*?)(\.[^.]*)?$/s.exec(item.thumbnailUrl === null ? item.name : pictureName(at + 1))!;
        let name = `${stem}${extension ?? ''}`;
        for (let number = 2; taken.has(name); number++) {
            name = `${stem} (${number})${extension ?? ''}`;
        }
        taken.add(name);

        return { ...item, name };
    });
}

// In memory and not in the browser's storage: what was said in a talk is not left behind on a shared computer.
let handed: Kept | null = null;

export function hand(kept: Kept): void {
    handed = kept;
}

/** What one answer holds, which is the server's page of a talk. */
const PAGE = 50;

export class HttpFailed extends Error {
    readonly status: number;

    constructor(status: number) {
        super(String(status));
        this.status = status;
    }
}

/**
 * The chosen messages as they read now. An open talk is not told of a deletion, and what its author has taken back
 * is not to be published from a screen that still shows it.
 */
export async function asOfNow(groupId: number, ids: number[]): Promise<TalkMessage[]> {
    const now: TalkMessage[] = [];
    for (let at = 0; at < ids.length; at += PAGE) {
        const response = await fetch(`/groups/${groupId}/talk/messages?only=${ids.slice(at, at + PAGE).join(',')}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new HttpFailed(response.status);
        }
        now.push(...((await response.json()) as { messages: TalkMessage[] }).messages);
    }

    return now;
}

/** Leaves it in place, since a render may be thrown away; the form that shows it calls {@link letGo}. */
export function handedTo(to: Kept['to'], groupId?: number): Kept | null {
    return handed !== null && handed.to === to && (groupId === undefined || handed.groupId === groupId) ? handed : null;
}

export function letGo(): void {
    handed = null;
}
