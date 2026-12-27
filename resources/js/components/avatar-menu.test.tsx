import { cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { AvatarMenu } from './avatar-menu';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { AuthUser } from '@/types';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { post: () => {} },
}));

const installed = vi.hoisted(() => ({ value: false }));
vi.mock('@/lib/standalone', () => ({ isStandalone: () => installed.value }));

afterEach(() => {
    cleanup();
    installed.value = false;
    delete (navigator as { clipboard?: unknown }).clipboard;
});

const user: AuthUser = { id: 1, name: 'Viewer', email: 'viewer@example.com', imageUrl: null, avatarColor: null, isAi: false };

function open(account: AuthUser) {
    renderWithProviders(<AvatarMenu user={account} />);
    fireEvent.keyDown(screen.getByRole('button', { name: 'Viewer Account menu' }), { key: 'Enter' });
}

test('the account menu leaves the admin panel to the sidebar row above it', () => {
    open({ ...user, canAccessAdmin: true });

    expect(screen.getByRole('menuitem', { name: 'Settings' })).toBeTruthy();
    expect(screen.queryByRole('menuitem', { name: 'Admin panel' })).toBeNull();
});

test("the page's address is copied from here in an installed app only", () => {
    const writeText = vi.fn(() => Promise.resolve());
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    open(user);
    expect(screen.queryByRole('menuitem', { name: "Copy this page's link" })).toBeNull();
    cleanup();

    installed.value = true;
    open(user);
    fireEvent.click(screen.getByRole('menuitem', { name: "Copy this page's link" }));

    expect(writeText).toHaveBeenCalledWith(window.location.href);
});
