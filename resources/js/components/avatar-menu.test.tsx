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

afterEach(cleanup);

const user: AuthUser = { id: 1, name: 'Viewer', email: 'viewer@example.com', imageUrl: null, avatarColor: null, isAi: false };

function open(account: AuthUser) {
    renderWithProviders(<AvatarMenu user={account} />);
    fireEvent.keyDown(screen.getByRole('button', { name: 'Account menu' }), { key: 'Enter' });
}

test('an administrator finds the admin panel in their account menu', () => {
    open({ ...user, canAccessAdmin: true });

    expect(screen.getByRole('menuitem', { name: 'Admin panel' }).getAttribute('href')).toBe('/admin');
});

test('a member without panel access gets no admin panel row', () => {
    open({ ...user, canAccessAdmin: false });

    expect(screen.getByRole('menuitem', { name: 'Settings' })).toBeTruthy();
    expect(screen.queryByRole('menuitem', { name: 'Admin panel' })).toBeNull();
});
