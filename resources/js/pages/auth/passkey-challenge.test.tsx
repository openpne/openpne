import { cleanup, fireEvent, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import PasskeyChallenge from './passkey-challenge';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const verify = vi.hoisted(() => ({ options: null as unknown }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@laravel/passkeys/react', () => ({
    usePasskeyVerify: (options: unknown) => {
        verify.options = options;

        return { verify: vi.fn(), isLoading: false, error: null, errorInstance: null, isSupported: true };
    },
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    useForm: () => ({
        data: { recovery_code: '' },
        setData: vi.fn(),
        post: (_url: string, options: { onError?: () => void }) => options.onError?.(),
        processing: false,
        errors: {},
        reset: vi.fn(),
    }),
    usePage: () => ({ props: { flash: {}, locale: 'en', name: 'OpenPNE', snsLogo: { color: '#1d4ed8', square: null, wide: null }, terms: {} } }),
}));

afterEach(cleanup);

test('the passkey is asked through the challenge routes, not the login screen', () => {
    // The login screen's routes would sign in whoever owns the passkey, skipping the challenged member.
    renderWithProviders(<PasskeyChallenge via={null} />);

    expect(verify.options).toMatchObject({ routes: { options: '/login/passkey/options', submit: '/login/passkey' } });
    expect(screen.getByRole('link', { name: 'Back to login' }).getAttribute('href')).toBe('/login');
});

test('a refused recovery code hands focus back to its field', () => {
    renderWithProviders(<PasskeyChallenge via={null} />);

    fireEvent.submit(screen.getByRole('button', { name: 'Sign in with a recovery code' }).closest('form')!);

    expect(document.activeElement?.id).toBe('recovery_code');
});
