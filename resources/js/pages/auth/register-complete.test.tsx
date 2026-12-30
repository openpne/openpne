import { cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import RegisterComplete from './register-complete';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    useForm: () => ({
        data: { name: '', password: '', password_confirmation: '', profile: {}, visibility: {} },
        setData: vi.fn(),
        post: vi.fn(),
        processing: false,
        errors: {},
        reset: vi.fn(),
    }),
    usePage: () => ({
        props: { token: 'x'.repeat(40), email: 'newcomer@example.com', external: page.external, externalOnly: page.externalOnly, fields: [], flash: {}, locale: 'en', name: 'OpenPNE', snsLogo: { color: '#1d4ed8', square: null, wide: null }, terms: {} },
    }),
}));

const page = vi.hoisted(() => ({ external: { account: null, providers: [] as { key: string; name: string; url: string }[] }, externalOnly: false }));

afterEach(() => {
    cleanup();
    page.external = { account: null, providers: [] };
    page.externalOnly = false;
});

test('the fixed address is the username a password manager saves the new password under', () => {
    renderWithProviders(<RegisterComplete />);

    const address = screen.getByLabelText('Email address') as HTMLInputElement;
    expect(address.getAttribute('autocomplete')).toBe('username');
    expect(address.value).toBe('newcomer@example.com');
    expect(address.readOnly).toBe(true);
    expect(screen.getByLabelText('Password *').getAttribute('autocomplete')).toBe('new-password');
});

test('the name field is labelled with the nickname term', () => {
    renderWithProviders(<RegisterComplete />);

    const nickname = screen.getByLabelText('%nickname% *');
    expect(nickname.getAttribute('name')).toBe('name');
    expect(nickname.getAttribute('autocomplete')).toBe('nickname');
    expect(nickname.getAttribute('maxlength')).toBe('255');
});

test('where nothing but an account registers, the form waits for one', () => {
    page.external = { account: null, providers: [{ key: 'company', name: 'Example', url: '/login/with/company?register=x' }] };
    page.externalOnly = true;
    renderWithProviders(<RegisterComplete />);

    expect(screen.getByRole('link', { name: 'Register with Example' }).getAttribute('href')).toBe('/login/with/company?register=x');
    expect(screen.queryByRole('textbox')).toBeNull();
});
