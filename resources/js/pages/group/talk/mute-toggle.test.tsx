import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { dismissHttpFailure, useHttpFailure } from '@/lib/http-exception';
import { renderWithProviders } from '@/lib/test-render';
import { TalkMuteToggle } from './mute-toggle';

vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));

function Failure() {
    return <output>{useHttpFailure()?.status}</output>;
}

afterEach(() => {
    cleanup();
    act(dismissHttpFailure);
    vi.unstubAllGlobals();
});

it.each([
    ['an answer that never comes', () => Promise.reject(new TypeError('Failed to fetch')), '0'],
    ['a refusal', () => Promise.resolve(new Response('{}', { status: 401 })), '401'],
])('tells of %s, and can be pressed again', async (_, answer, status) => {
    vi.stubGlobal('fetch', vi.fn(answer));
    renderWithProviders(
        <>
            <TalkMuteToggle groupId={1} muted={false} />
            <Failure />
        </>,
    );

    await act(async () => void fireEvent.click(screen.getByRole('button', { name: 'Mute' })));

    await vi.waitFor(() => expect(screen.getByRole('status').textContent).toBe(status), 2000);
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Mute' }).disabled).toBe(false);
});
