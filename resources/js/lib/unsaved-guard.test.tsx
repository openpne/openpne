import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { fakeT } from './test-i18n';
import { renderWithProviders } from './test-render';
import { type GuardedVisit, installUnsavedGuard } from './unsaved-guard';
import { useUnsavedGuard } from './use-unsaved-guard';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

type Listener = (event: { detail: never }) => boolean | void;
const listeners = new Map<string, Listener>();
const visit = vi.fn();
const emit = (type: string, detail: object = {}) => listeners.get(type)?.({ detail: detail as never });

// Once for the file: the listeners it puts on the window stay, as they do in the app.
installUnsavedGuard({
    on: (type: string, callback: Listener) => {
        listeners.set(type, callback);

        return () => {};
    },
    visit,
} as unknown as Parameters<typeof installUnsavedGuard>[0]);

/** Stands where Inertia's own popstate listener does. */
const inertiaPopstate = vi.fn();

function Page({ unsaved }: { unsaved: boolean }) {
    useUnsavedGuard(unsaved);

    return <ConfirmDialogHost />;
}

const visitTo = (path: string, options: Partial<GuardedVisit> = {}): GuardedVisit => ({
    url: new URL(path, window.location.href),
    method: 'get',
    async: false,
    prefetch: false,
    preserveState: false,
    ...options,
});

const popstate = (state: unknown) => window.dispatchEvent(new PopStateEvent('popstate', { state }));
const answer = async (name: string) => {
    fireEvent.click(await screen.findByRole('button', { name }));
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
};
const unloadAsks = () => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));

beforeEach(() => {
    window.history.replaceState({ page: 'compose' }, '', '/diary/new');
    window.addEventListener('popstate', inertiaPopstate);
});

afterEach(() => {
    cleanup();
    emit('navigate');
    window.removeEventListener('popstate', inertiaPopstate);
    vi.restoreAllMocks();
    visit.mockClear();
    inertiaPopstate.mockClear();
});

test('a page that holds nothing is left unasked', () => {
    renderWithProviders(<Page unsaved={false} />);

    expect(emit('before', { visit: visitTo('/friend/list') })).not.toBe(false);
    popstate({ page: 'home' });
    expect(inertiaPopstate).toHaveBeenCalledOnce();
    expect(unloadAsks()).toBe(false);
});

test('a link asks, and keeping on writing stays', async () => {
    renderWithProviders(<Page unsaved />);

    act(() => expect(emit('before', { visit: visitTo('/friend/list') })).toBe(false));
    await answer('Keep writing');

    expect(visit).not.toHaveBeenCalled();
    expect(emit('before', { visit: visitTo('/friend/list') })).toBe(false);
});

test('leaving repeats the visit with what it carried, and goes through', async () => {
    renderWithProviders(<Page unsaved />);
    const onHttpException = () => {};

    act(() => expect(emit('before', { visit: { ...visitTo('/friend/list'), onHttpException } })).toBe(false));
    await answer('Leave');

    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0]?.[0].pathname).toBe('/friend/list');
    expect(visit.mock.calls[0]?.[1]).toMatchObject({ onHttpException });
    expect(emit('before', { visit: visitTo('/friend/list') })).not.toBe(false);
    expect(unloadAsks()).toBe(false);
});

test.each([
    ['its own submission', visitTo('/diary/create', { method: 'post' }), false],
    ['a prefetch', visitTo('/friend/list', { prefetch: true, async: true }), false],
    ['a reload behind the page', visitTo('/diary/new', { async: true, preserveState: true }), false],
    ['a visit that keeps the form', visitTo('/diary/new?q=a', { preserveState: true }), false],
    ['signing out', visitTo('/logout', { method: 'post', preserveState: true }), true],
])('%s is asked about or not', (_what, visited, asked) => {
    renderWithProviders(<Page unsaved />);

    act(() => expect(emit('before', { visit: visited }) === false).toBe(asked));
});

test('going back asks with the page and its address still in place, and leaving takes the step', async () => {
    renderWithProviders(<Page unsaved />);
    const back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
    window.history.replaceState({ page: 'home' }, '', '/');

    act(() => void popstate({ page: 'home' }));
    expect(inertiaPopstate).not.toHaveBeenCalled();
    expect(window.location.pathname).toBe('/diary/new');
    expect(window.history.state).toEqual({ page: 'compose' });
    await answer('Leave');

    expect(back).toHaveBeenCalledOnce();
    popstate({ page: 'home' });
    expect(inertiaPopstate).toHaveBeenCalledOnce();
});

test('a hash on the same page is not a departure', () => {
    renderWithProviders(<Page unsaved />);

    popstate(null);

    expect(inertiaPopstate).toHaveBeenCalledOnce();
    expect(screen.queryByRole('alertdialog')).toBeNull();
});

test.each([
    ['sent', () => (emit('start', { visit: visitTo('/friend/list') }), emit('finish', { visit: visitTo('/friend/list') }))],
    ['answered by a failed prefetch', () => emit('httpException')],
])('a visit %s that left the page standing after a yes asks again', async (_how, fail) => {
    renderWithProviders(<Page unsaved />);
    act(() => void emit('before', { visit: visitTo('/friend/list') }));
    await answer('Leave');

    vi.useFakeTimers();
    fail();
    vi.runAllTimers();
    vi.useRealTimers();

    expect(unloadAsks()).toBe(true);
});

test('a submission answered by a full load is let go', () => {
    renderWithProviders(<Page unsaved />);
    emit('location');
    expect(unloadAsks()).toBe(true);

    emit('start', { visit: visitTo('/diary/create', { method: 'post' }) });
    emit('location');
    expect(unloadAsks()).toBe(false);
});

test('the question goes once a submission under way leaves nothing to lose', async () => {
    const { rerender } = renderWithProviders(<Page unsaved />);
    act(() => void emit('before', { visit: visitTo('/friend/list') }));
    expect(await screen.findByRole('alertdialog')).toBeTruthy();

    rerender(<Page unsaved={false} />);
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

    expect(screen.queryByRole('alertdialog')).toBeNull();
    expect(visit).not.toHaveBeenCalled();
});
