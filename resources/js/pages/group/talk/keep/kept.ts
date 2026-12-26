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
export function keepFor(to: Kept['to'], chosen: TalkMessage[], group: { id: number; membersOnly: boolean }): Kept {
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
    };
}

// In memory and not in the browser's storage: what was said in a talk is not left behind on a shared computer.
let handed: Kept | null = null;

export function hand(kept: Kept): void {
    handed = kept;
}

/** Leaves it in place, since a render may be thrown away; the form that shows it calls {@link letGo}. */
export function handedTo(to: Kept['to'], groupId?: number): Kept | null {
    return handed !== null && handed.to === to && (groupId === undefined || handed.groupId === groupId) ? handed : null;
}

export function letGo(): void {
    handed = null;
}
