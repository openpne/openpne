import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { Polls } from './poll';
import { PostHere } from '@/lib/polls/post-here';
import type { PollData } from '@/lib/polls/types';
import { answer, wire } from '@/lib/test-fetch';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children?: React.ReactNode }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: { locale: 'en', timezone: 'Asia/Tokyo' } }),
    router: {},
}));

beforeEach(() => vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} }));
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

const poll = (over: Partial<PollData> = {}, counts: [number, boolean][] = [[2, false], [1, false]]): PollData => ({
    id: 7, question: 'Which day?', isAsked: false, multiple: false, showsNames: true, closesAt: null, ended: false, voters: 3, canVote: true, needs: null, canManage: false, url: 'https://sns.example.com/polls/7', source: null,
    options: counts.map(([count, mine], index) => ({ id: 10 + index, label: ['Sat', 'Sun'][index]!, count, mine, faces: [] })),
    ...over,
});
const source = { author: 'Aoi', place: 'Picnic', url: '/topics/1#poll-7' };
const choice = (name: string, within_: HTMLElement = document.body) => within(within_).getByRole('button', { name: new RegExp(`^${name}`) });

test('a press is drawn at once and then as the server has it', async () => {
    const net = wire();
    renderWithProviders(<Polls of={{ poll: poll() }} />);

    fireEvent.click(choice('Sat'));
    expect(choice('Sat').getAttribute('aria-pressed')).toBe('true');
    expect(choice('Sat').textContent).toContain('3 people');
    await waitFor(() => expect(net.fetch).toHaveBeenCalledTimes(1));
    expect([net.url(0), net.init(0).body]).toEqual(['/polls/7/vote', JSON.stringify({ option: 10, chosen: true })]);

    await net.settle(0, answer({ poll: poll({ voters: 5 }, [[4, true], [1, false]]), message: null }));
    expect(choice('Sat').textContent).toContain('4 people');
    expect(screen.getByText(/5 people voted/)).toBeTruthy();
});

test('presses are written one after another, the last one last', async () => {
    const net = wire();
    renderWithProviders(<Polls of={{ poll: poll() }} />);

    fireEvent.click(choice('Sat'));
    fireEvent.click(choice('Sun'));
    await waitFor(() => expect(net.fetch).toHaveBeenCalledTimes(1));
    await net.settle(0, answer({ poll: poll({}, [[3, true], [1, false]]) }));
    expect(choice('Sun').getAttribute('aria-pressed')).toBe('true');
    expect(choice('Sat').getAttribute('aria-pressed')).toBe('false');
    await waitFor(() => expect(net.fetch).toHaveBeenCalledTimes(2));
    expect(net.init(1).body).toBe(JSON.stringify({ option: 11, chosen: true }));
});

test('a double click is one vote', async () => {
    const net = wire();
    renderWithProviders(<Polls of={{ poll: poll() }} />);

    fireEvent.click(choice('Sat'), { detail: 1 });
    fireEvent.click(choice('Sat'), { detail: 2 });
    await waitFor(() => expect(net.fetch).toHaveBeenCalled());
    await net.settle(0, answer({ poll: poll({}, [[3, true], [1, false]]) }));
    expect(net.fetch).toHaveBeenCalledTimes(1);
    expect(choice('Sat').getAttribute('aria-pressed')).toBe('true');
});

test('a refused press goes back and says so', async () => {
    const net = wire();
    renderWithProviders(<Polls of={{ poll: poll() }} />);

    fireEvent.click(choice('Sat'));
    await waitFor(() => expect(net.fetch).toHaveBeenCalled());
    await net.drop(0);
    expect(choice('Sat').getAttribute('aria-pressed')).toBe('false');
    expect(screen.getByRole('alert').textContent).toBe('Could not save. Try again.');
});

test('a press on a poll that has ended meanwhile shows it ended', async () => {
    const net = wire();
    renderWithProviders(<Polls of={{ poll: poll() }} />);

    fireEvent.click(choice('Sat'));
    await waitFor(() => expect(net.fetch).toHaveBeenCalled());
    await net.settle(0, answer({ poll: poll({ ended: true }), message: 'This poll has ended.' }, 409));
    expect(screen.getByRole('alert').textContent).toBe('This poll has ended.');
    expect(screen.queryByRole('button', { name: /^Sat/ })).toBeNull();
});

test('a poll and its link on one page move together, each keeping its place', async () => {
    const net = wire();
    renderWithProviders(
        <>
            <Polls of={{ poll: poll({ isAsked: true }) }} />
            <Polls of={{ linkedPoll: poll({ source }) }} />
        </>,
    );
    const [own, linked] = screen.getAllByRole('group') as [HTMLElement, HTMLElement];

    fireEvent.click(choice('Sun', linked));
    await waitFor(() => expect(net.fetch).toHaveBeenCalled());
    await net.settle(0, answer({ poll: poll({ voters: 4 }, [[2, false], [2, true]]) }));

    expect(choice('Sun', own).getAttribute('aria-pressed')).toBe('true');
    expect([own.id, linked.id]).toEqual(['poll-7', '']);
    expect(within(own).queryByText('Which day?')).toBeNull();
    expect(within(linked).getByText('Which day?')).toBeTruthy();
    expect(within(linked).getByRole('link', { name: 'Picnic' }).getAttribute('href')).toBe('/topics/1#poll-7');
});

test('a deadline passing on an open page ends the poll there', () => {
    vi.useFakeTimers({ now: new Date('2026-12-24T12:00:00Z') });
    renderWithProviders(<Polls of={{ poll: poll({ closesAt: '2026-12-24T12:01:00Z' }) }} />);
    expect(choice('Sat')).toBeTruthy();

    act(() => void vi.advanceTimersByTime(60_001));
    expect(screen.queryByRole('button', { name: /^Sat/ })).toBeNull();
    expect(screen.getByText(/Ended/)).toBeTruthy();
});

test('a reader who cannot vote is told why, and names are offered only where they are shown', () => {
    const { unmount } = renderWithProviders(<Polls of={{ poll: poll({ canVote: false, needs: 'signIn' }) }} />);
    expect(screen.getByRole('link', { name: 'Log in to vote' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'See who chose' })).toBeNull();
    unmount();

    renderWithProviders(<Polls of={{ poll: poll({ canVote: false, needs: 'join', showsNames: false }) }} />);
    expect(screen.getByText(/Join this/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'See who chose' })).toBeNull();
});

test('its author posts the result once it has ended', async () => {
    const post = vi.fn(() => Promise.resolve());
    renderWithProviders(
        <PostHere value={post}>
            <Polls of={{ poll: poll({ canManage: true, ended: true }) }} />
        </PostHere>,
    );
    fireEvent.keyDown(screen.getByRole('button', { name: 'Poll actions' }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'Post the result here' }));

    expect(post).toHaveBeenCalledWith('The result of the poll:\nhttps://sns.example.com/polls/7');
});
