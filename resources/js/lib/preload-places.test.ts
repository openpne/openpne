import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { pageModules, pagePath } from './page-modules';
import { PLACES, preloadPlaces } from './preload-places';

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

it('names pages that exist', () => {
    expect(PLACES.filter((name) => !(pagePath(name) in pageModules))).toEqual([]);
});

it('fetches them one after another, once the page has had its time', async () => {
    const load = vi.fn(() => Promise.resolve());
    preloadPlaces(load);
    expect(load).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(3_000);

    expect(load.mock.calls.flat()).toEqual(PLACES);
});

it('stops quietly at the first that cannot be fetched', async () => {
    const load = vi.fn(() => Promise.reject(new Error('offline')));
    preloadPlaces(load);

    await vi.advanceTimersByTimeAsync(3_000);

    expect(load).toHaveBeenCalledTimes(1);
});

it('leaves a browser that saves data alone', async () => {
    vi.stubGlobal('navigator', { connection: { saveData: true } });
    const load = vi.fn();
    preloadPlaces(load);

    await vi.advanceTimersByTimeAsync(3_000);

    expect(load).not.toHaveBeenCalled();
});
