import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { GAP_MS, type Live, RETRY_MS, SILENCE_MS, SPREAD_MS, startLive } from './live';
import { visibility, wire } from './test-fetch';

const ticket = (token = 'one', seconds = 600) => ({ topic: 'room/5', token, seconds });

/** An answer whose body the test writes, ended by the request's own signal as a browser ends it. */
function line(init: RequestInit) {
    let controller!: ReadableStreamDefaultController<Uint8Array>;
    const body = new ReadableStream<Uint8Array>({ start: (c) => void (controller = c) });
    init.signal?.addEventListener('abort', () => controller.error(new DOMException('aborted', 'AbortError')));

    return {
        response: { ok: true, status: 200, body } as Response,
        say: async (text: string) => {
            controller.enqueue(new TextEncoder().encode(text));
            await vi.advanceTimersByTimeAsync(0);
        },
        end: async () => {
            controller.close();
            await vi.advanceTimersByTimeAsync(0);
        },
    };
}

const refusal = (status: number) => ({ ok: false, status, body: null }) as Response;
const pass = (ms: number) => vi.advanceTimersByTimeAsync(ms);

let net: ReturnType<typeof wire>;
let live: Live;
const told = vi.fn();

async function open(i = 0) {
    const stream = line(net.init(i));
    await net.settle(i, stream.response);

    return stream;
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.spyOn(Math, 'random').mockReturnValue(0);
    net = wire();
    live = startLive(ticket(), told);
});

afterEach(() => {
    live.stop();
    told.mockReset();
    vi.restoreAllMocks();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    Reflect.deleteProperty(document, 'visibilityState');
});

test('it listens with the ticket and without the session, and asks once for what came before it did', async () => {
    expect(net.url(0)).toBe('/.well-known/mercure?match=room%2F5');
    expect(net.init(0)).toMatchObject({ credentials: 'omit', headers: { Authorization: 'Bearer one' } });
    expect(live.isOpen()).toBe(false);

    await open();
    expect(live.isOpen()).toBe(true);
    await pass(SPREAD_MS);
    expect(told).toHaveBeenCalledTimes(1);
});

test('a heartbeat tells nothing, a change does even when it comes in pieces, and a burst is one', async () => {
    const stream = await open();
    await pass(GAP_MS);
    told.mockClear();

    await stream.say(':\n\n');
    await pass(GAP_MS);
    expect(told).not.toHaveBeenCalled();

    await stream.say('dat');
    await stream.say('a: room/5\n\n');
    await pass(0);
    expect(told).toHaveBeenCalledTimes(1);

    await stream.say('data: room/5\n\ndata: room/5\n\n');
    await stream.say('data: room/5\n\n');
    await pass(GAP_MS - 1);
    expect(told).toHaveBeenCalledTimes(1);
    await pass(1);
    expect(told).toHaveBeenCalledTimes(2);
});

test('a line that ends is opened again with the same ticket, later each time it fails', async () => {
    const stream = await open();
    await stream.end();
    expect(live.isOpen()).toBe(false);

    await pass(RETRY_MS);
    expect(net.fetch).toHaveBeenCalledTimes(2);
    await net.drop(1);
    await pass(RETRY_MS);
    expect(net.fetch).toHaveBeenCalledTimes(2);
    await pass(RETRY_MS);
    expect(net.fetch).toHaveBeenCalledTimes(3);
    expect(net.init(2)).toMatchObject({ headers: { Authorization: 'Bearer one' } });
});

test('a refused ticket is not tried again: a new one is wanted, and used once the wait is over', async () => {
    await net.settle(0, refusal(401));
    expect(live.wantsTicket()).toBe(true);

    live.renew(ticket('two'));
    expect(live.wantsTicket()).toBe(false);
    expect(net.fetch).toHaveBeenCalledTimes(1);
    await pass(RETRY_MS);
    expect(net.init(1)).toMatchObject({ headers: { Authorization: 'Bearer two' } });
});

test('a ticket brought after the wait was over is used at once', async () => {
    await net.settle(0, refusal(401));
    await pass(RETRY_MS * 2);
    expect(net.fetch).toHaveBeenCalledTimes(1);

    live.renew(ticket('two'));
    expect(net.fetch).toHaveBeenCalledTimes(2);
});

test('a ticket is renewed before it ends, and the old line stays until the new one is open', async () => {
    const first = await open();
    await pass(GAP_MS);
    told.mockClear();
    for (let waited = GAP_MS; waited < 450_000; waited += 25_000) {
        await first.say(':\n\n');
        await pass(25_000);
    }
    expect(live.wantsTicket()).toBe(true);
    expect(live.isOpen()).toBe(true);

    live.renew(ticket('two'));
    expect(net.init(0).signal?.aborted).toBe(false);
    const second = await open(1);
    expect(net.init(0).signal?.aborted).toBe(true);
    expect(live.isOpen()).toBe(true);
    await pass(GAP_MS);
    expect(told).toHaveBeenCalledTimes(1);

    await second.say('data: room/5\n\n');
    await pass(0);
    expect(told).toHaveBeenCalledTimes(2);
    expect(net.fetch).toHaveBeenCalledTimes(2);
});

test('a hub that went silent, or never answers, is let go', async () => {
    await pass(SILENCE_MS);
    expect(net.init(0).signal?.aborted).toBe(true);
    await net.drop(0);
    await pass(RETRY_MS);
    const stream = await open(1);
    await stream.say(':\n\n');
    await pass(SILENCE_MS - 1);
    expect(live.isOpen()).toBe(true);
    await pass(1);
    expect(live.isOpen()).toBe(false);
});

test('a hidden page lets the line go and opens it on return; a stopped one does nothing more', async () => {
    await open();
    visibility('hidden');
    live.visibility();
    await pass(0);
    expect(net.init(0).signal?.aborted).toBe(true);
    expect(live.isOpen()).toBe(false);
    await pass(RETRY_MS * 10);
    expect(net.fetch).toHaveBeenCalledTimes(1);

    visibility('visible');
    live.visibility();
    expect(net.fetch).toHaveBeenCalledTimes(2);
    told.mockClear();
    await open(1);
    live.stop();
    await pass(SILENCE_MS * 2);
    expect(net.init(1).signal?.aborted).toBe(true);
    expect(told).not.toHaveBeenCalled();
    expect(net.fetch).toHaveBeenCalledTimes(2);
});
