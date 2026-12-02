import { cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import ConfigMfa from './mfa';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: 'member/config/mfa', url: '/member/config/mfa', props: { auth: { user: { id: 1 } }, locale: 'en' } }),
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { visit: () => {}, post: () => {} },
    useForm: (data: Record<string, unknown>) => ({ data, errors: {}, processing: false, setData: () => {}, post: () => {}, reset: () => {}, clearErrors: () => {}, resetAndClearErrors: () => {} }),
}));

afterEach(cleanup);

const WITH_PASSKEY = 'Signing in with your password will still ask for your passkey. Your recovery codes will stop working.';
const WITHOUT = 'Your password alone will sign you in again. Your recovery codes will stop working too.';

test.each([
    { hasPasskey: true, said: WITH_PASSKEY, unsaid: WITHOUT },
    { hasPasskey: false, said: WITHOUT, unsaid: WITH_PASSKEY },
])('removing the app says what a password sign-in still asks (passkey $hasPasskey)', ({ hasPasskey, said, unsaid }) => {
    renderWithProviders(<ConfigMfa state="enabled" hasPasskey={hasPasskey} />);

    expect(screen.getByText(said)).toBeTruthy();
    expect(screen.queryByText(unsaid)).toBeNull();
});
