// @vitest-environment happy-dom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({ post: vi.fn(), props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({ router: { post: inertia.post }, usePage: () => ({ props: { locale: 'en', timezone: 'UTC', translations: {}, ...inertia.props } }) }));

import { PasswordHelpNotice } from '@/components/password-help-notice';

const asked = { kind: 'asked', id: 7, helper: 'Hanako', device: 'iPhone', at: '2027-01-01T00:00:00+00:00', until: '2027-01-02T00:00:00+00:00', usable: false };

afterEach(() => {
    cleanup();
    inertia.post.mockClear();
});

describe('PasswordHelpNotice', () => {
    it('shows nothing when nothing is asked', () => {
        inertia.props = { passwordHelpNotice: null };
        expect(render(<PasswordHelpNotice />).container.textContent).toBe('');
    });

    it('sends the answer for the request it shows', () => {
        inertia.props = { passwordHelpNotice: asked };
        render(<PasswordHelpNotice />);
        fireEvent.click(screen.getByRole('button', { name: 'Not me, stop it' }));
        fireEvent.click(screen.getByRole('button', { name: 'It is me' }));
        expect(inertia.post.mock.calls.map(([url, data]) => [url, data])).toEqual([
            ['/member/config/password-help/requests/7', { answer: 'stop' }],
            ['/member/config/password-help/requests/7', { answer: 'mine' }],
        ]);
    });

    it('can only be stopped once it can be used, and not at all afterwards', () => {
        inertia.props = { passwordHelpNotice: { ...asked, usable: true } };
        const { rerender } = render(<PasswordHelpNotice />);
        expect(screen.queryByRole('button', { name: 'It is me' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Not me, stop it' })).toBeTruthy();
        inertia.props = { passwordHelpNotice: { ...asked, kind: 'held' } };
        rerender(<PasswordHelpNotice />);
        expect(screen.queryAllByRole('button')).toEqual([]);
    });
});
