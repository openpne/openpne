import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import GroupPhotos from './photos';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fakeT } from '@/lib/test-i18n';

const inertia = vi.hoisted(() => ({ props: {} as Record<string, unknown>, get: vi.fn() }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/lib/use-date-format', () => ({
    useDateFormat: () => ({ siteDay: (iso: string) => iso.slice(0, 10), civilMonth: (year: number, month: number) => `${year}/${month}`, civilMonthShort: String, currentYear: () => 2026 }),
}));
vi.mock('@/components/load-older', () => ({ LoadOlder: ({ children }: { children: ReactNode }) => <>{children}</> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }: { children: ReactNode; href: string }) => <a {...props}>{children}</a>,
    usePage: () => ({ url: '/groups/7/photos', props: inertia.props }),
    router: { get: inertia.get },
}));

afterEach(cleanup);

const photo = (id: number, at: string, source: string, href: string) => ({
    source,
    href,
    at,
    image: { id, url: `/${id}.jpg`, thumbnailUrl: `/${id}-t.jpg`, fitSources: [], width: 100, height: 100 },
});

function show(data: ReturnType<typeof photo>[]) {
    inertia.props = { group: { id: 7, name: 'Cyclists' }, photos: { data }, streamGeneration: 'g' };
    render(<GroupPhotos />, { wrapper: TooltipProvider });
}

test('the pictures stand under their months, and the viewer pages across them with a way to each post', () => {
    show([
        photo(3, '2026-08-05T00:00:00Z', 'talk', '/groups/7/talk?m=3'),
        photo(2, '2026-07-31T00:00:00Z', 'topicComment', '/topics/1#comment-2'),
        // The ids of two kinds of picture are counted apart.
        photo(2, '2026-07-30T00:00:00Z', 'event', '/events/9'),
    ]);

    expect(screen.getAllByRole('heading').map((heading) => heading.textContent)).toEqual(['2026/8Jump to a month', '2026/7']);

    fireEvent.click(screen.getByRole('button', { name: 'Open photo 2' }));
    const viewer = within(screen.getByRole('dialog'));
    expect(viewer.getByText('2 / 3')).toBeTruthy();
    expect(viewer.getByRole('link', { name: 'View this comment' }).getAttribute('href')).toBe('/topics/1#comment-2');

    fireEvent.click(viewer.getByRole('button', { name: 'Next image' }));
    expect(viewer.getByRole('link', { name: 'View this event' }).getAttribute('href')).toBe('/events/9');
});

test('a group without a picture says so', () => {
    show([]);

    expect(screen.getByText('No photos to show.')).toBeTruthy();
    expect(screen.queryByRole('button')).toBeNull();
});

test('the name of the first month asks for the months once and opens them, each a link', () => {
    show([photo(3, '2026-08-05T00:00:00Z', 'talk', '/groups/7/talk?m=3')]);
    fireEvent.click(screen.getByRole('button', { name: /^2026\/8/ }));
    expect(inertia.get).toHaveBeenCalledWith('/groups/7/photos', {}, expect.objectContaining({ only: ['months'] }));

    act(() => {
        inertia.props = { ...inertia.props, months: [{ year: 2026, month: 8, count: 1 }, { year: 2024, month: 5, count: 12 }] };
        inertia.get.mock.lastCall![2].onSuccess();
    });
    expect(screen.getByRole('link', { name: '2026/8, 1 photo' }).getAttribute('aria-current')).toBe('true');
    fireEvent.click(screen.getByRole('button', { name: 'Show earlier years' }));
    expect(screen.getByRole('link', { name: '2024/5, 12 photos' }).getAttribute('href')).toBe('/groups/7/photos?month=2024-05');

    fireEvent.click(screen.getByRole('button', { name: /^2026\/8/ }));
    expect(screen.queryByRole('link')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /^2026\/8/ }));
    expect(screen.getAllByRole('link')).not.toHaveLength(0);
    expect(inertia.get).toHaveBeenCalledTimes(1);
});
