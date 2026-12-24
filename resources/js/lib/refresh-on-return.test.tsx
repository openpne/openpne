import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { AWAY_MS, installRefreshOnReturn, mayRefresh } from '@/lib/refresh-on-return';

const member = { auth: { user: { id: 1 } }, enabledFeatures: {} };
const opened = (component: string, scrollProps?: Record<string, unknown>) => ({ component, props: { ...member, group: { id: 1, name: 'g', imageUrl: null }, posts: [] }, scrollProps });

test('a page that is read may be read again; a form, a talk and a guest page may not', () => {
    expect(mayRefresh(opened('dashboard'), false)).toBe(true);
    expect(mayRefresh(opened('notifications/index'), true)).toBe(true);
    // Shows a new code once.
    expect(mayRefresh(opened('member/config/recovery-codes'), true)).toBe(false);
    expect(mayRefresh(opened('member/config/ai/show'), true)).toBe(false);
    expect(mayRefresh(opened('diary/new'), true)).toBe(false);
    expect(mayRefresh(opened('group/talk/index'), true)).toBe(false);
    expect(mayRefresh(opened('auth/login'), true)).toBe(false);
    expect(mayRefresh({ component: 'dashboard', props: { auth: { user: null } } }, true)).toBe(false);
});

test('a list with more parts is read again only at its head', () => {
    const more = { posts: { previousPage: null, nextPage: 'abc' } };
    expect(mayRefresh(opened('dashboard', more), false)).toBe(false);
    expect(mayRefresh(opened('dashboard', more), true)).toBe(true);
    expect(mayRefresh(opened('dashboard', { posts: { previousPage: null, nextPage: null } }), false)).toBe(true);
});

const reload = vi.fn();
let holds = false;
let navigate: (event: { detail: { page: ReturnType<typeof opened> } }) => void = () => {};
installRefreshOnReturn(
    {
        on: (_type, callback) => {
            navigate = callback;

            return () => {};
        },
        reload,
    },
    () => holds,
);

const turn = (state: 'hidden' | 'visible') => {
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue(state);
    document.dispatchEvent(new Event('visibilitychange'));
};
const leaveFor = (ms: number) => {
    turn('hidden');
    vi.advanceTimersByTime(ms);
    turn('visible');
};

beforeEach(() => {
    vi.useFakeTimers();
    reload.mockReset();
    holds = false;
    navigate({ detail: { page: opened('dashboard') } });
});
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

test('coming back after a while reads the page again, once, and soon after does not', () => {
    leaveFor(AWAY_MS - 1);
    expect(reload).not.toHaveBeenCalled();
    leaveFor(AWAY_MS);
    expect(reload).toHaveBeenCalledTimes(1);
    turn('visible');
    expect(reload).toHaveBeenCalledTimes(1);
});

test('writing that is not saved keeps the page as it is', () => {
    holds = true;
    leaveFor(AWAY_MS);
    expect(reload).not.toHaveBeenCalled();
});
