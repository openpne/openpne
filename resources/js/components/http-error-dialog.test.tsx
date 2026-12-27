import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ConfirmDialogHost, useConfirm } from '@/components/confirm-dialog';
import { copyFor, HttpErrorDialog } from '@/components/http-error-dialog';
import { dismissHttpFailure, installHttpExceptionHandling, raiseHttpFailure } from '@/lib/http-exception';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));

const visit = { url: new URL('https://sns.example.com/'), async: false, prefetch: false };

describe('copyFor', () => {
    it('maps the statuses a member can meet to their own words and action', () => {
        expect(copyFor(419)).toMatchObject({ title: 'Your session has expired', action: 'sign-in' });
        expect(copyFor(0)).toMatchObject({ title: 'Could not connect', action: 'close' });
        expect(copyFor(401).action).toBe('sign-in');
        expect(copyFor(403)).toMatchObject({ title: 'You cannot do that', action: 'close' });
        expect(copyFor(404)).toMatchObject({ title: 'Not Found', action: 'close' });
        expect(copyFor(409)).toMatchObject({ title: 'You are signed in to another account', action: 'reload' });
        expect(copyFor(413)).toMatchObject({ title: 'Too large to send', action: 'close' });
        expect(copyFor(429)).toMatchObject({ title: 'Too Many Requests', action: 'close' });
        expect(copyFor(503)).toMatchObject({ title: 'Under maintenance', action: 'close' });
    });

    it('treats anything else as a generic failure with a reload on offer', () => {
        for (const status of [500, 502, 504, 418]) {
            expect(copyFor(status)).toMatchObject({ title: 'Something went wrong', action: 'reload' });
        }
    });
});

it("speaks the document's language", () => {
    document.documentElement.lang = 'ja';
    renderWithProviders(<HttpErrorDialog />);
    act(() => raiseHttpFailure(413));
    expect(screen.getByRole('alertdialog').textContent).toContain('大きすぎて送信できません');
    act(dismissHttpFailure);
    cleanup();
    document.documentElement.lang = '';
});

describe('focus on closing', () => {
    let off = () => {};

    afterEach(() => {
        off();
        act(dismissHttpFailure);
        cleanup();
    });

    const fail = () =>
        act(() => {
            document.dispatchEvent(new CustomEvent('inertia:httpException', { cancelable: true, detail: { response: { status: 413, data: '', headers: {} } } }));
        });

    it('goes back to the button that was pressed, which is disabled while the request waits', async () => {
        off = installHttpExceptionHandling();
        const page = (sending: boolean) => (
            <>
                <button disabled={sending}>Send</button>
                <HttpErrorDialog />
            </>
        );
        const { rerender } = renderWithProviders(page(false));
        const send = screen.getByRole('button', { name: 'Send' });

        send.focus();
        document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit } }));
        rerender(page(true));
        // The test DOM keeps focus on a button that becomes disabled; a browser drops it.
        send.blur();
        fail();
        rerender(page(false));
        expect(screen.getByRole('alertdialog')).toBeTruthy();
        fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        await waitFor(() => expect(document.activeElement).toBe(send));
    });

    it('goes back to the button that asked for confirmation, not to the confirmation that is gone', async () => {
        off = installHttpExceptionHandling();
        function Page() {
            const confirm = useConfirm();
            const [sending, setSending] = useState(false);
            const remove = async () => {
                if (await confirm({ title: 'Delete this?' })) {
                    document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit } }));
                    setSending(true);
                    setTimeout(() => {
                        fail();
                        setSending(false);
                    }, 20);
                }
            };

            return (
                <button disabled={sending} onClick={() => void remove()}>
                    Delete
                </button>
            );
        }
        renderWithProviders(
            <>
                <Page />
                <ConfirmDialogHost />
                <HttpErrorDialog />
            </>,
        );
        const remove = screen.getByRole('button', { name: 'Delete' });
        remove.focus();
        fireEvent.click(remove);
        const ok = await screen.findByRole('button', { name: 'OK' });
        ok.focus();
        fireEvent.click(ok);

        expect(await screen.findByText('Shorten the text or reduce the attachments, then send it again.')).toBeTruthy();
        fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
        await waitFor(() => expect(document.activeElement).toBe(remove));
    });

    it('moves focus to nothing from a visit that already finished', async () => {
        off = installHttpExceptionHandling();
        renderWithProviders(
            <>
                <button>Save</button>
                <HttpErrorDialog />
            </>,
        );
        const save = screen.getByRole('button', { name: 'Save' });

        save.focus();
        document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit } }));
        document.dispatchEvent(new CustomEvent('inertia:finish', { detail: { visit } }));
        save.blur();
        act(() => raiseHttpFailure(500));
        fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
        await new Promise((resolve) => setTimeout(resolve, 20));

        expect(document.activeElement).not.toBe(save);
    });

    it('stays with the first opener when a second failure arrives over the open dialog', async () => {
        off = installHttpExceptionHandling();
        renderWithProviders(
            <>
                <input aria-label="Title" />
                <HttpErrorDialog />
            </>,
        );
        const title = screen.getByRole('textbox', { name: 'Title' });

        title.focus();
        fail();
        fail();
        fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });

        await waitFor(() => expect(document.activeElement).toBe(title));
    });
});
