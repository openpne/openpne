import { xsrfHeader } from '@/lib/csrf';

/** A record as the site keeps it; `data` is the tool's own JSON, which nothing outside the frame reads. */
export interface ToolRecord {
    id: number;
    data: string;
    by: { id: number; name: string } | null;
    at: string;
    version: number;
}

/** `changed` and `gone`: another member was first. `full`, `too-large`, `too-many`, `failed`: it was not kept. */
export type Refusal = 'changed' | 'gone' | 'full' | 'too-large' | 'too-many' | 'untouched' | 'failed';

export class Refused extends Error {
    constructor(readonly why: Refusal) {
        super(why);
    }
}

/** All a tool can reach of the site. */
export interface ToolStore {
    list: () => Promise<ToolRecord[]>;
    add: (data: string) => Promise<ToolRecord>;
    change: (id: number, data: string, version: number) => Promise<ToolRecord>;
    remove: (id: number) => Promise<void>;
    /** Told of what others wrote, and of what was written here. Returns the way to stop. */
    listen: (told: (records: ToolRecord[]) => void) => () => void;
}

export const POLL_MS = 15_000;

/** The tool's own records on the site, and no other address: the ids are numbers by the time they come here. */
export function siteStore(base: string): ToolStore {
    let known: { version: number; records: ToolRecord[] } | null = null;
    const listeners = new Set<(records: ToolRecord[]) => void>();

    const call = async (path: string, body?: Record<string, unknown>) => {
        const response = await fetch(`${base}/records${path}`, {
            method: body === undefined ? 'GET' : 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(body === undefined ? {} : { 'Content-Type': 'application/json', ...xsrfHeader() }) },
            body: body === undefined ? undefined : JSON.stringify(body),
        }).catch(() => {
            throw new Refused('failed');
        });
        const answer = (await response.json().catch(() => null)) as unknown;
        if (!response.ok || answer === null) {
            throw new Refused(response.status === 409 ? (answer as { refused: Refusal }).refused : response.status === 422 ? 'too-large' : response.status === 429 ? 'too-many' : 'failed');
        }

        return answer;
    };
    const refresh = async () => {
        const answer = (await call(`?seen=${known?.version ?? ''}`)) as { version: number; records: ToolRecord[] | null };
        if (answer.records !== null) {
            known = { version: answer.version, records: answer.records };
            listeners.forEach((told) => told(answer.records!));
        }

        return known!.records;
    };
    const write = async (path: string, body: Record<string, unknown>) => {
        try {
            return ((await call(path, body)) as { record: ToolRecord }).record;
        } finally {
            // Also after a refusal: what another member did first is then on the screen.
            void refresh().catch(() => {});
        }
    };

    return {
        list: refresh,
        add: (data) => write('', { data }),
        change: (id, data, version) => write(`/${id}`, { data, version }),
        remove: async (id) => void (await write(`/${id}/delete`, {})),
        listen: (told) => {
            listeners.add(told);
            const look = () => document.visibilityState === 'visible' && void refresh().catch(() => {});
            const timer = window.setInterval(look, POLL_MS);
            document.addEventListener('visibilitychange', look);

            return () => {
                listeners.delete(told);
                window.clearInterval(timer);
                document.removeEventListener('visibilitychange', look);
            };
        },
    };
}

/** For trying a tool, with what `first` brings where it brings anything: nothing leaves the page. */
export function tryingStore(me: { id: number; name: string }, first: () => Promise<ToolRecord[]> = () => Promise.resolve([])): ToolStore {
    let records: ToolRecord[] = [];
    let next = 1;
    let begun: Promise<void> | null = null;
    const begin = () =>
        (begun ??= first().then((brought) => {
            records = brought;
            next = Math.max(0, ...brought.map((one) => one.id)) + 1;
        }));
    const listeners = new Set<(records: ToolRecord[]) => void>();
    const tell = () => listeners.forEach((told) => told(records));
    const made = (id: number, data: string, version: number): ToolRecord => ({ id, data, by: me, at: new Date().toISOString(), version });

    return {
        list: async () => {
            await begin();

            return records;
        },
        add: async (data) => {
            await begin();
            const record = made(next++, data, 1);
            records = [...records, record];
            tell();

            return record;
        },
        change: async (id, data, version) => {
            await begin();
            if (!records.some((one) => one.id === id)) {
                throw new Refused('gone');
            }
            const record = made(id, data, version + 1);
            records = records.map((one) => (one.id === id ? record : one));
            tell();

            return record;
        },
        remove: async (id) => {
            await begin();
            records = records.filter((one) => one.id !== id);
            tell();
        },
        listen: (told) => {
            listeners.add(told);

            return () => void listeners.delete(told);
        },
    };
}
