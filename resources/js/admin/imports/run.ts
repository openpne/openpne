import type { Post, SourceFile, SourceGroup } from './types.ts';

/** ImportsController::BATCH */
const BATCH = 200;
/** Characters of one request, well under the smallest `post_max_size` a host sets. */
const BATCH_LENGTH = 400_000;
const WAITS = [2000, 8000, 30000];

/** How the server answered: null when it did not. */
export interface Answer {
    status: number | null;
    body: unknown;
}

/** Sends to an address under the screen's; a test answers in its place. */
export type Send = (path: string, body: object | FormData) => Promise<Answer>;

export interface Progress {
    posts: number;
    files: number;
}

export interface Outcome {
    added: Progress;
    /** Files that could not be brought in, with what the server or this device said of it. */
    failed: { name: string; at: string; why: string }[];
}

/** The run cannot go on: `message` is the server's where it has one. */
export class RunStopped extends Error {
    readonly status: number | null;

    constructor(status: number | null, message = '') {
        super(message);
        this.status = status;
    }
}

export interface Hands {
    send: Send;
    /** Makes a file fit to send: a picture smaller, the rest as it is. */
    ready: (file: Blob, name: string) => Promise<File>;
    maxBytes: number;
    tooLarge: string;
    unreadable: string;
    /** Said in place of the only file of a post with no words. */
    lost: (name: string) => string;
    stopped: () => boolean;
    wait: (ms: number) => Promise<void>;
}

/** Everything of one group, in order. Run again, it adds only what is not there. */
export async function runImport(id: number, { posts }: SourceGroup, hands: Hands, onProgress: (done: Progress) => void): Promise<Outcome> {
    const { send, stopped, wait } = hands;
    const outcome: Outcome = { added: { posts: 0, files: 0 }, failed: [] };
    const done: Progress = { posts: 0, files: 0 };

    const ask = async (path: string, body: object | FormData): Promise<Answer> => {
        for (let tries = 0; ; tries++) {
            if (stopped()) {
                throw new RunStopped(null, 'stopped');
            }
            const answer = await send(`/${id}${path}`, body);
            const passing = answer.status === null || answer.status === 429 || answer.status >= 500;
            if (!passing || tries >= WAITS.length) {
                return answer;
            }
            await wait(WAITS[tries]!);
        }
    };
    const must = async <Body>(path: string, body: object): Promise<Body> => {
        const answer = await ask(path, body);
        if (answer.status !== 200) {
            throw new RunStopped(answer.status, said(answer));
        }

        return answer.body as Body;
    };
    const write = async (batch: Post[]) => {
        if (batch.length > 0) {
            outcome.added.posts += (await must<{ added: number }>('/posts', { posts: batch.map(row) })).added;
            done.posts += batch.length;
            onProgress({ ...done });
        }
    };

    const put = async (post: Post, numbers: number[]): Promise<number> => {
        let put = 0;
        for (const number of numbers) {
            const file = post.files[number - 1]!;
            const why = await putFile(post, number, file);
            if (why === null) {
                put++;
            } else {
                outcome.failed.push({ name: file.name, at: post.at, why });
            }
            done.files++;
            onProgress({ ...done });
        }
        outcome.added.files += put;

        return put;
    };
    const putFile = async (post: Post, number: number, file: SourceFile): Promise<string | null> => {
        const form = new FormData();
        form.set('post', JSON.stringify(row(post)));
        form.set('number', String(number));
        let ready: File;
        try {
            ready = await hands.ready(await file.read(), file.name);
        } catch {
            return hands.unreadable;
        }
        if (ready.size > hands.maxBytes) {
            return hands.tooLarge;
        }
        form.set('file', ready);
        const answer = await ask('/files', form);
        if (answer.status === 200) {
            return null;
        }
        if (answer.status === 413) {
            return hands.tooLarge;
        }
        if (answer.status !== 422) {
            throw new RunStopped(answer.status, said(answer));
        }

        return said(answer);
    };

    let batch: Post[] = [];
    let length = 0;
    const flush = async () => {
        const full = batch;
        [batch, length] = [[], 0];
        await write(full);
        const withFiles = full.filter(({ files }) => files.length > 0);
        if (withFiles.length > 0) {
            const missing = await must<number[][]>('/missing', { posts: withFiles.map(({ kind, id, files }) => ({ kind, id, count: files.length })) });
            for (const [n, post] of withFiles.entries()) {
                done.files += post.files.length - missing[n]!.length;
                await put(post, missing[n]!);
            }
        }
    };
    for (const post of posts) {
        const size = JSON.stringify(row(post)).length;
        // Without words it is written with its first file; those after it have to wait for it, to stay after it.
        if (post.kind !== 'topic' && post.text.trim() === '') {
            await flush();
            const [missing] = await must<number[][]>('/missing', { posts: [{ kind: post.kind, id: post.id, count: post.files.length }] });
            const before = post.files.length - missing!.length;
            done.files += before;
            const added = await put(post, missing!);
            outcome.added.posts += before === 0 && added > 0 ? 1 : 0;
            if (before === 0 && added === 0 && missing!.length > 0) {
                await write([{ ...post, text: post.files.map(({ name }) => hands.lost(name)).join('\n') }]);
            } else {
                done.posts++;
                onProgress({ ...done });
            }
            continue;
        }
        if (batch.length >= BATCH || length + size > BATCH_LENGTH) {
            await flush();
        }
        batch.push(post);
        length += size;
    }
    await flush();

    return outcome;
}

const row = ({ kind, id, at, person, title, text, replyTo, topic }: Post) => ({ kind, id, at, person, title, text, replyTo, topic });

function said({ body }: Answer): string {
    const { errors, message } = (body ?? {}) as { errors?: Record<string, string[]>; message?: string };

    return Object.values(errors ?? {})[0]?.[0] ?? message ?? '';
}
