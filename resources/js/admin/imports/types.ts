export type Source = 'line' | 'slack' | 'discord' | 'whatsapp' | 'table';

/** A file of a message: one the export holds, or one it only links to, which the server fetches. */
export type SourceFile = { name: string; read: () => Promise<Blob>; size: number } | { name: string; url: string; size: number };

export interface SourceMessage {
    /** The same each time this message is exported, so that a second import passes it over. */
    key: string;
    /** ISO 8601; without an offset where the export gives the clock of the device, which is taken for the site's. */
    at: string;
    author: { key: string; name: string };
    body: string;
    replyTo?: string;
    files: SourceFile[];
    /** Pictures put together here, whose sender is not known. */
    album?: true;
}

/** What an export holds, or says there was, that has no place in a talk or was not in it. */
export type Left = 'pictures' | 'notices' | 'reactions' | 'files';

export interface Conversation {
    source: Source;
    key: string;
    name: string;
    /** `private` for a channel only some could read, `direct` for a talk of two. */
    reach: 'open' | 'private' | 'direct';
    /** In the order they were said. */
    messages: SourceMessage[];
    left: Partial<Record<Left, number>>;
}

export interface Reading {
    conversations: Conversation[];
    /** Direct messages found and not offered: the two who wrote them did not hand them over. */
    directs: number;
    /** Files nothing was found in. */
    unread: string[];
}

export class UnreadableExport extends Error {}
