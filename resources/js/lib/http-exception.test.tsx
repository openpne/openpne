import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { dismissHttpFailure, installHttpExceptionHandling, raiseHttpFailure, useHttpFailure } from '@/lib/http-exception';

function fire(status: number, headers: Record<string, string> = {}): CustomEvent {
    const event = new CustomEvent('inertia:httpException', { cancelable: true, detail: { response: { status, data: '', headers } } });
    document.dispatchEvent(event);

    return event;
}

describe('installHttpExceptionHandling', () => {
    let off: (() => void) | null = null;

    afterEach(() => {
        off?.();
        off = null;
        dismissHttpFailure();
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
