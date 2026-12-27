import { render } from '@testing-library/react';
import { type ReactNode } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { AdminLayout } from '@/admin/admin-layout';

vi.mock('@inertiajs/react', () => ({
    router: { on: vi.fn() },
    Link: ({ href, children, 'aria-current': current }: { href: string; children?: ReactNode; 'aria-current'?: 'page' | 'true' }) => (
        <a href={href} aria-current={current}>
            {children}
        </a>
    ),
    usePage: () => ({
        url: '/admin',
        props: {
            name: 'SNS',
            panelName: 'SNS Admin panel',
            locale: 'en',
            flash: {},
            navigation: [
                {
                    label: null,
                    items: [{ label: 'Dashboard', url: 'http://localhost:3000/admin', inApp: true }],
                },
                { label: 'Package', items: [{ label: 'Broken', url: 'http://', inApp: false }] },
            ],
        },
    }),
}));
vi.mock('@/lib/i18n', () => ({ useT: () => (key: string) => key }));

afterEach(() => {
    vi.restoreAllMocks();
    Reflect.deleteProperty(Element.prototype, 'scrollIntoView');
});

/** Newer browsers answer scrollIntoView() with a promise, which an effect must not hand to React as its clean-up. */
it('leaves the menu in a browser whose scrollIntoView returns a promise', () => {
    Element.prototype.scrollIntoView = vi.fn(() => Promise.resolve()) as unknown as Element['scrollIntoView'];
    window.history.replaceState({}, '', '/admin');
    const error = vi.spyOn(console, 'error').mockImplementation(() => undefined);

    const { unmount } = render(<AdminLayout>page</AdminLayout>);
    expect(Element.prototype.scrollIntoView).toHaveBeenCalled();
    unmount();

    expect(error).not.toHaveBeenCalled();
});

it('stands beside a row of a package whose address is none', () => {
    window.history.replaceState({}, '', '/admin');

    const { getByRole } = render(<AdminLayout>page</AdminLayout>);

    expect(getByRole('link', { name: 'Dashboard' }).getAttribute('aria-current')).toBe('page');
    expect(getByRole('link', { name: 'Broken' }).getAttribute('aria-current')).toBeNull();
});
