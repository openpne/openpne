export interface SourceFile {
    name: string;
    size: number;
    read: () => Promise<Blob>;
}

export type Kind = 'message' | 'topic' | 'comment';

/** A line of an import file, with what it names put in its place (App\Features\Import\ImportedPost). */
export interface Post {
    kind: Kind;
    id: string;
    /** ISO 8601; without an offset it is on the site's clock. */
    at: string;
    person: { id: string; name: string };
    title?: string;
    text: string;
    replyTo?: string;
    /** The id of the topic a comment is on. */
    topic?: string;
    files: SourceFile[];
}

export interface SourceGroup {
    id: string;
    name: string;
    /** In the order to send: topics, their comments, messages; each by time, and within one time as the file has them. */
    posts: Post[];
}

export interface Reading {
    /** The name of the service. */
    source: string;
    groups: SourceGroup[];
    /** Files no line names. */
    unnamed: string[];
}

/** What is wrong with an import file: for the one who made it, usually an AI, and so in English alone. */
export interface Problem {
    line: number | null;
    text: string;
}

export class UnreadableFile extends Error {}
