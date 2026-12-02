import { cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import MemberConfig from './config';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post: () => {}, delete: () => {} },
    useForm: (data: Record<string, unknown>) => ({ data, errors: {}, processing: false, setData: () => {}, post: () => {}, patch: () => {}, delete: () => {}, reset: () => {}, clearErrors: () => {}, resetAndClearErrors: () => {} }),
}));

afterEach(cleanup);

function renderHub(passkeys: number, totp: boolean) {
    inertia.page = {
        component: 'member/config',
        url: '/member/config',
        props: {
            auth: { user: { id: 1, name: 'Rin' } },
            locale: 'en',
            timezone: 'Asia/Tokyo',
            form: {
                email: { value: 'rin@example.com' },
                passkeys: { count: passkeys },
                mfa: { enabled: totp },
                recoveryCodes: { count: 0 },
                locale: { value: 'en', options: [{ value: 'en', label: 'English' }] },
            },
        },
    };

    return renderWithProviders(<MemberConfig />);
}

function rowValue(title: string): string | null {
    return screen.getByRole('heading', { level: 3, name: title }).nextElementSibling?.textContent ?? null;
}

test.each([
    { passkeys: 1, totp: false, expected: 'Not set up' },
    { passkeys: 0, totp: true, expected: 'Configured' },
    { passkeys: 2, totp: true, expected: 'Configured' },
    { passkeys: 0, totp: false, expected: 'Not set up' },
])('the authenticator app row speaks for the app alone (passkeys $passkeys, app $totp)', ({ passkeys, totp, expected }) => {
    renderHub(passkeys, totp);

    expect(rowValue('Authenticator app')).toBe(expected);
    expect(screen.queryByText(/two[- ]factor/i)).toBeNull();
});
