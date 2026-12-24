import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { pageModules, pagePath } from './page-modules';
import { PLACES, preloadPlaces } from './preload-places';

const WAIT_MS = 3_000;

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

function start(ahead: (name: string) => Promise<boolean>) {
    const listeners: Record<string, (event: unknown) => void> = {};
    preloadPlaces({ on: ((name: string, listener: (event: unknown) => void) => (listeners[name] = listener)) as never }, ahead);

    return {
        fire: (name: string) => listeners[name]?.({}),
        open: (user: object | null) => listeners.navigate?.({ detail: { page: { props: { auth: { user } } } } }),
    };
}

it('names pages that exist', () => {
    expect(PLACES.filter((name) => !(pagePath(name) in pageModules))).toEqual([]);
});

it('fetches them one after another, once the page has had its time', async () => {
    const ahead = vi.fn(() => Promise.resolve(true));
    start(ahead).open({ id: 1 });
    expect(ahead).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(WAIT_MS);

    expect(ahead.mock.calls.flat()).toEqual(PLACES);
});

it('waits for a member, who may sign in without a new document', async () => {
    const ahead = vi.fn(() => Promise.resolve(true));
    const app = start(ahead);
    app.open(null);
    await vi.advanceTimersByTimeAsync(WAIT_MS);
    expect(ahead).not.toHaveBeenCalled();

    app.open({ id: 1 });
    await vi.advanceTimersByTimeAsync(WAIT_MS);

    expect(ahead).toHaveBeenCalledTimes(PLACES.length);
});

it('makes way for a visit, and goes on after it', async () => {
    const answers: ((fetched: boolean) => void)[] = [];
    const ahead = vi.fn(() => new Promise<boolean>((resolve) => answers.push(resolve)));
    const app = start(ahead);
    app.open({ id: 1 });
    await vi.advanceTimersByTimeAsync(WAIT_MS);

    app.fire('start');
    answers[0]!(true);
    await vi.advanceTimersByTimeAsync(WAIT_MS);
    expect(ahead).toHaveBeenCalledTimes(1);

    app.fire('finish');
    await vi.advanceTimersByTimeAsync(WAIT_MS);
    expect(ahead.mock.calls.flat()).toEqual(PLACES.slice(0, 2));
});

it('gives up at the first that cannot be fetched', async () => {
    const ahead = vi.fn(() => Promise.resolve(false));
    const app = start(ahead);
    app.open({ id: 1 });
    await vi.advanceTimersByTimeAsync(WAIT_MS);

    app.open({ id: 1 });
    await vi.advanceTimersByTimeAsync(WAIT_MS);

    expect(ahead).toHaveBeenCalledTimes(1);
});

it('leaves a browser that saves data alone', async () => {
    vi.stubGlobal('navigator', { connection: { saveData: true } });
    const ahead = vi.fn(() => Promise.resolve(true));
    start(ahead).open({ id: 1 });

    await vi.advanceTimersByTimeAsync(WAIT_MS);

    expect(ahead).not.toHaveBeenCalled();
});
