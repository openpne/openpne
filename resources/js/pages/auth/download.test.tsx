import { cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import Download from './download';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const remembered = vi.hoisted(() => ({ started: false, set: vi.fn() }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/layouts/auth-layout', () => ({ AuthLayout: ({ children }: { children: ReactNode }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    useRemember: () => [remembered.started, remembered.set],
}));

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    remembered.started = false;
});

test('the download starts by itself, and the page keeps a way to start it again and a way home', () => {
    const assign = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
    renderWithProviders(<Download url="/f/show/3.pdf" fileName="a.pdf" start />);

    expect(assign).toHaveBeenCalledExactlyOnceWith('/f/show/3.pdf');
    expect(remembered.set).toHaveBeenCalledWith(true);
    expect(screen.getByRole('link', { name: 'Download' }).getAttribute('href')).toBe('/f/show/3.pdf');
    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
});

test('coming back to the page does not download it again', () => {
    remembered.started = true;
    const assign = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
    renderWithProviders(<Download url="/f/show/3.pdf" fileName="a.pdf" start />);

    expect(assign).not.toHaveBeenCalled();
});

test('a page loaded again does not download it again', () => {
    const assign = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
    renderWithProviders(<Download url="/f/show/3.pdf" fileName="a.pdf" start={false} />);

    expect(assign).not.toHaveBeenCalled();
});
