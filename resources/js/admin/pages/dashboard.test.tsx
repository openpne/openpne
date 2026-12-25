import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import DashboardPage from './dashboard';

vi.mock('@/lib/i18n', () => ({ useT: () => (text: string) => text }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: {} }),
}));

afterEach(cleanup);

const step = (text: string, onServer: boolean) => ({ text, screen: null, createsGroup: false, onServer });
const show = (...steps: ReturnType<typeof step>[]) =>
    render(<DashboardPage title="Dashboard" url="/admin" note={null} links={[]} steps={steps} secondFactor={null} statistics={[]} recentMembers={[]} />);

test('the server is spoken of only beside a line that is done there', () => {
    show(step('Invite the first members', false));
    expect(screen.getByText('Each line goes once it is done.')).toBeTruthy();
    cleanup();

    show(step('Invite the first members', false), step('Mail is not sent', true));
    expect(screen.getByText(/whoever runs the server/)).toBeTruthy();
});
