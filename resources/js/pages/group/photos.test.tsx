import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import GroupPhotos from './photos';
import { TooltipProvider } from '@/components/ui/tooltip';
import { fakeT } from '@/lib/test-i18n';

const inertia = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/lib/use-date-format', () => ({
    useDateFormat: () => ({ siteDay: (iso: string) => iso.slice(0, 10), civilMonth: (year: number, month: number) => `${year}/${month}` }),
}));
vi.mock('@/components/load-older', () => ({ LoadOlder: ({ children }: { children: ReactNode }) => <>{children}</> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }: { children: ReactNode; href: string }) => <a {...props}>{children}</a>,
    usePage: () => ({ props: inertia.props }),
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

    expect(screen.getAllByRole('heading').map((heading) => heading.textContent)).toEqual(['2026/8', '2026/7']);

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
