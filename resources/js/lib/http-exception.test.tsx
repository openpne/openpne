import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { dismissHttpFailure, installHttpExceptionHandling, raiseHttpFailure, raiseUnanswered, useHttpFailure } from '@/lib/http-exception';

function fire(status: number, headers: Record<string, string> = {}): CustomEvent {
    const event = new CustomEvent('inertia:httpException', { cancelable: true, detail: { response: { status, data: '', headers } } });
    document.dispatchEvent(event);

    return event;
}

interface Visit {
    url: URL;
    method: string;
    async: boolean;
    prefetch: boolean;
    onNetworkError?: (error: Error) => boolean | void;
}

function visit(url: string, options: Partial<Visit> = {}): Visit {
    return { url: new URL(url, 'https://sns.example.com'), method: 'get', async: false, prefetch: false, ...options };
}

const prefetchOf = (url: string) => visit(url, { async: true, prefetch: true });

function tell(type: 'before' | 'start' | 'finish', of: Visit): CustomEvent {
    const event = new CustomEvent(`inertia:${type}`, { cancelable: true, detail: { visit: of } });
    document.dispatchEvent(event);

    return event;
}

/** What the router does when the request of this visit gets no answer. */
function lose(sent: Visit): boolean | void {
    return sent.onNetworkError?.(new Error('Network error'));
}

describe('installHttpExceptionHandling', () => {
    let off: (() => void) | null = null;

    afterEach(() => {
        off?.();
        off = null;
        dismissHttpFailure();
        vi.useRealTimers();
    });

    it('a failure is not said over the page that comes next', () => {
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());
        act(() => {
            fire(404);
        });
        act(() => {
            document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: {} } }));
        });

        expect(result.current).toBeNull();
    });

    it('nor is a lost connection, whose word comes a second late', () => {
        vi.useFakeTimers();
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());
        raiseUnanswered();
        document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: {} } }));
        act(() => {
            vi.advanceTimersByTime(5000);
        });

        expect(result.current).toBeNull();
    });

    it('cancels the raw overlay and records the status', () => {
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());

        let event: CustomEvent | null = null;
        act(() => {
            event = fire(503);
        });

        expect(event!.defaultPrevented).toBe(true);
        expect(result.current).toMatchObject({ status: 503 });
    });

    it('leaves an Inertia page with an error status to the router', () => {
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());

        let event: CustomEvent | null = null;
        act(() => {
            event = fire(403, { 'x-inertia': 'true' });
        });

        expect(event!.defaultPrevented).toBe(false);
        expect(result.current).toBeNull();
    });

    it('lets the overlay through once uninstalled', () => {
        off = installHttpExceptionHandling();
        off();
        off = null;

        expect(fire(500).defaultPrevented).toBe(false);
    });

    it('goes back to what a request outside a visit was made from, unless something has the focus', () => {
        const { result } = renderHook(() => useHttpFailure());
        const button = document.body.appendChild(document.createElement('button'));
        const other = document.body.appendChild(document.createElement('button'));

        act(() => raiseHttpFailure(500, button));
        expect(result.current?.returnTo).toBe(button);

        act(dismissHttpFailure);
        other.focus();
        act(() => raiseHttpFailure(500, button));
        expect(result.current?.returnTo).toBe(other);

        button.remove();
        other.remove();
    });

    describe('a request without an answer', () => {
        const failure = () => {
            const { result } = renderHook(() => useHttpFailure());
            act(() => void vi.runAllTimers());

            return result.current?.status;
        };
        const send = (sent: Visit) => {
            tell('before', sent);
            tell('start', sent);

            return sent;
        };

        beforeEach(() => {
            vi.useFakeTimers();
            off = installHttpExceptionHandling();
        });

        it.each([
            ['a visit', visit('/diary/1')],
            ['a deletion sent beside another request', visit('/diary/comment/delete/1', { method: 'post', async: true })],
        ])('is told of for %s', (_, sent) => {
            send(sent);
            lose(sent);

            expect(failure()).toBe(0);
        });

        it.each([
            ['a refresh or a poll', visit('/timeline', { async: true })],
            ['a prefetch nobody pressed', prefetchOf('/timeline')],
        ])('is not told of for %s', (_, sent) => {
            send(sent);
            lose(sent);

            expect(failure()).toBeUndefined();
        });

        it('is not laid to a save under way at the same address', () => {
            const refresh = send(visit('/member/config/notifications', { async: true }));
            send(visit('/member/config/notifications', { method: 'post' }));
            lose(refresh);

            expect(failure()).toBeUndefined();
        });

        it('is told of for the second of two presses, whose first is interrupted', () => {
            const first = send(visit('/diary/1'));
            const second = visit('/diary/1');
            tell('before', second);
            tell('finish', first);
            tell('start', second);
            lose(second);

            expect(failure()).toBe(0);
        });

        it('is told of when the press took up its own prefetch', () => {
            const prefetch = send(prefetchOf('/diary/1'));
            tell('before', visit('/diary/1#c2'));
            lose(prefetch);

            expect(failure()).toBe(0);
        });

        it('is not told of when the press was held back, by the question about unsaved text', () => {
            const prefetch = send(prefetchOf('/timeline'));
            const held = visit('/timeline');
            document.addEventListener('inertia:before', (event) => event.preventDefault(), { once: true });
            expect(tell('before', held).defaultPrevented).toBe(true);
            lose(prefetch);

            expect(failure()).toBeUndefined();
        });

        it('is not told of for a prefetch after an earlier press on the same link', () => {
            send(prefetchOf('/timeline'));
            tell('before', visit('/timeline'));
            lose(send(prefetchOf('/timeline')));

            expect(failure()).toBeUndefined();
        });

        it('is left to a visit that handles it', () => {
            const handled = send(visit('/reauth', { method: 'post', onNetworkError: () => false }));

            expect(lose(handled)).toBe(false);
            expect(failure()).toBeUndefined();
        });

        it('is not told of when the page is being left', () => {
            lose(send(visit('/diary/1')));
            window.dispatchEvent(new Event('pagehide'));

            expect(failure()).toBeUndefined();
        });
    });

    it('clears on dismiss', () => {
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());

        act(() => {
            fire(419);
        });
        act(() => {
            dismissHttpFailure();
        });

        expect(result.current).toBeNull();
    });
});
