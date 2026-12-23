import { cleanup, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import NotificationSettings from './notifications';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: 'a',
    router: { post: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: page.props }),
}));

afterEach(cleanup);

const kind = (name: string, dependOnNot: string | null, mailInherited: boolean) => ({
    kind: name,
    caption: name,
    dependOnNot,
    channels: ['web', 'mail'],
    web: true,
    mail: false,
    siteDefault: { web: false, mail: mailInherited },
});

test.each([
    [true, 'New %diaries% — Email notifications (default)'],
    [false, 'New %diaries% — Email notifications'],
])('an everyone / friends-only choice says what it is about and whether the site made it (%s)', (inherited, name) => {
    page.props = {
        form: { groups: [{ key: 'diary', caption: 'Diary', kinds: [kind('all', null, inherited), kind('friends', 'all', inherited)] }] },
        mutedRooms: [],
        pushSettings: { enabled: false },
        push: null,
    };
    renderWithProviders(<NotificationSettings />);

    expect(screen.getByRole('group', { name })).toBeTruthy();
    expect(screen.getByRole('group', { name: 'New %diaries% — In-app notifications' })).toBeTruthy();
    expect(screen.getByText('New %diaries%')).toBeTruthy();
});
