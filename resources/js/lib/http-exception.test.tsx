import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { dismissHttpFailure, installHttpExceptionHandling, raiseHttpFailure, useHttpFailure } from '@/lib/http-exception';

function fire(status: number, headers: Record<string, string> = {}): CustomEvent {
    const event = new CustomEvent('inertia:httpException', { cancelable: true, detail: { response: { status, data: '', headers } } });
    document.dispatchEvent(event);

    return event;
}

function visit(type: 'before' | 'finish', url: string, options: { async?: boolean; prefetch?: boolean } = {}): void {
    document.dispatchEvent(new CustomEvent(`inertia:${type}`, { detail: { visit: { url: new URL(url), async: false, prefetch: false, ...options } } }));
}

function loseConnection(url: string): void {
    document.dispatchEvent(new CustomEvent('inertia:networkError', { detail: { error: Object.assign(new Error('Network error'), { url }) } }));
}

describe('installHttpExceptionHandling', () => {
    let off: (() => void) | null = null;

    afterEach(() => {
        off?.();
        off = null;
        dismissHttpFailure();
        vi.useRealTimers();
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

    it('tells of a visit that got no answer', () => {
        vi.useFakeTimers();
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());

        visit('before', 'https://sns.example.com/diary/1#c2');
        loseConnection('https://sns.example.com/diary/1');
        act(() => void vi.runAllTimers());

        expect(result.current).toMatchObject({ status: 0 });
    });

    it('does not take leaving the page for a lost connection', () => {
        vi.useFakeTimers();
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());

        visit('before', 'https://sns.example.com/diary/1');
        loseConnection('https://sns.example.com/diary/1');
        window.dispatchEvent(new Event('pagehide'));
        act(() => void vi.runAllTimers());

        expect(result.current).toBeNull();
    });

    it('keeps quiet about a poll or a prefetch, also while the member waits for something else', () => {
        vi.useFakeTimers();
        off = installHttpExceptionHandling();
        const { result } = renderHook(() => useHttpFailure());
        const poll = 'https://sns.example.com/timeline';

        visit('before', poll, { async: true });
        loseConnection(poll);
        visit('before', poll, { prefetch: true });
        loseConnection(poll);
        visit('before', 'https://sns.example.com/diary');
        loseConnection(poll);
        visit('finish', 'https://sns.example.com/diary');
        loseConnection('https://sns.example.com/diary');
        // Answered by the prefetch of its press, so without a finish.
        visit('before', poll);
        document.dispatchEvent(new CustomEvent('inertia:success', { detail: {} }));
        loseConnection(poll);
        act(() => void vi.runAllTimers());
        expect(result.current).toBeNull();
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
