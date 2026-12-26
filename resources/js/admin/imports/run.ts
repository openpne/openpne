import type { Conversation, SourceFile, SourceMessage } from './types.ts';

/** TalkImportsController::BATCH */
const BATCH = 200;
/** Characters of one request, well under the smallest `post_max_size` a host sets. */
const BATCH_LENGTH = 400_000;
/** ImportedMessage::MAX_BODY */
const MAX_BODY = 16_000;
const WAITS = [2000, 8000, 30000];

/** How the server answered: null when it did not. */
export interface Answer {
    status: number | null;
    body: unknown;
}

/** Sends to an address under the screen's; a test answers in its place. */
export type Send = (path: string, body: object | FormData) => Promise<Answer>;

export interface Progress {
    messages: number;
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
    /** Said in place of the only file of a message with no words. */
    lost: (name: string) => string;
    stopped: () => boolean;
    wait: (ms: number) => Promise<void>;
}

/** Everything of one conversation, in order. Run again, it adds only what is not there. */
export async function runImport(id: number, { messages }: Conversation, hands: Hands, onProgress: (done: Progress) => void): Promise<Outcome> {
    const { send, stopped, wait } = hands;
    const outcome: Outcome = { added: { messages: 0, files: 0 }, failed: [] };
    const done: Progress = { messages: 0, files: 0 };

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
    const write = async (batch: SourceMessage[]) => {
        if (batch.length > 0) {
            outcome.added.messages += (await must<{ added: number }>('/messages', { messages: batch.map(row) })).added;
            done.messages += batch.length;
            onProgress({ ...done });
        }
    };

    const put = async (message: SourceMessage, numbers: number[]): Promise<number> => {
        let put = 0;
        for (const number of numbers) {
            const file = message.files[number - 1]!;
            const why = await putFile(message, number, file);
            if (why === null) {
                put++;
            } else {
                outcome.failed.push({ name: file.name, at: message.at, why });
            }
            done.files++;
            onProgress({ ...done });
        }
        outcome.added.files += put;

        return put;
    };
    const putFile = async (message: SourceMessage, number: number, file: SourceFile): Promise<string | null> => {
        const form = new FormData();
        form.set('message', JSON.stringify(row(message)));
        form.set('number', String(number));
        form.set('name', file.name.slice(-255));
        if ('url' in file) {
            form.set('url', file.url);
        } else {
            let ready: File;
            try {
                ready = await hands.ready(await file.read(), file.name);
            } catch {
                return file.name;
            }
            if (ready.size > hands.maxBytes) {
                return hands.tooLarge;
            }
            form.set('file', ready);
        }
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

    let batch: SourceMessage[] = [];
    let length = 0;
    const flush = async () => {
        const full = batch;
        [batch, length] = [[], 0];
        await write(full);
        const withFiles = full.filter(({ files }) => files.length > 0);
        if (withFiles.length > 0) {
            const missing = await must<number[][]>('/missing', { messages: withFiles.map(({ key, files }) => ({ key, count: files.length })) });
            for (const [n, message] of withFiles.entries()) {
                done.files += message.files.length - missing[n]!.length;
                await put(message, missing[n]!);
            }
        }
    };
    for (const message of messages.flatMap(parts)) {
        const size = JSON.stringify(row(message)).length;
        // Without words it is written with its first file; those after it have to wait for it, to stay after it.
        if (message.body.trim() === '') {
            await flush();
            const [missing] = await must<number[][]>('/missing', { messages: [{ key: message.key, count: message.files.length }] });
            const before = message.files.length - missing!.length;
            done.files += before;
            const added = await put(message, missing!);
            outcome.added.messages += before === 0 && added > 0 ? 1 : 0;
            if (before === 0 && added === 0 && missing!.length > 0) {
                await write([{ ...message, body: message.files.map(({ name }) => hands.lost(name)).join('\n') }]);
            } else {
                done.messages++;
                onProgress({ ...done });
            }
            continue;
        }
        if (batch.length >= BATCH || length + size > BATCH_LENGTH) {
            await flush();
        }
        batch.push(message);
        length += size;
    }
    await flush();

    return outcome;
}

const row = ({ key, at, author, body, replyTo }: SourceMessage) => ({ key: key.slice(0, 500), at, author, body, ...(replyTo !== undefined && { replyTo: replyTo.slice(0, 500) }) });

/** One longer than a message may be here, in several; the files stay with the first. */
function parts(message: SourceMessage): SourceMessage[] {
    const letters = message.body.length > MAX_BODY ? [...message.body] : [];
    if (letters.length <= MAX_BODY) {
        return [message];
    }

    return Array.from({ length: Math.ceil(letters.length / MAX_BODY) }, (_, n) => ({
        ...message,
        key: n === 0 ? message.key : `${message.key.slice(0, 480)}\npart ${n + 1}`,
        body: letters.slice(n * MAX_BODY, (n + 1) * MAX_BODY).join(''),
        files: n === 0 ? message.files : [],
    }));
}

function said({ body }: Answer): string {
    const { errors, message } = (body ?? {}) as { errors?: Record<string, string[]>; message?: string };

    return Object.values(errors ?? {})[0]?.[0] ?? message ?? '';
}
