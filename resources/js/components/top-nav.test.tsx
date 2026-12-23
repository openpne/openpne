import { cleanup, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { TopNav } from './top-nav';
import { headingVariants } from '@/components/ui/heading';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { type Chrome, resolveChrome } from '@/lib/member-chrome';
import type { AuthUser, FeatureKey } from '@/types';

// useT reads the Inertia page for its term map, which a component test has no page to give it.
vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

// The bar reads the whole Inertia page and links with the router's Link, so both are stood in for;
// `Link` stays an anchor to keep the roles the assertions below are about.
const inertia = vi.hoisted(() => ({ page: {} as { component: string; url: string; props: Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => inertia.page,
    Link: ({ href, children, ...rest }: { href: string; children?: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { visit: () => {}, on: () => () => {} },
}));

afterEach(cleanup);

const allOn = Object.fromEntries(
    ['diary', 'directMessage', 'timeline', 'group', 'groupTopic', 'groupEvent', 'groupTalk', 'friend', 'mcp'].map((unit) => [unit, true]),
) as Record<FeatureKey, boolean>;

const user: AuthUser = { id: 1, name: 'Viewer', email: 'viewer@example.com', imageUrl: null, avatarColor: null, isAi: false };

/** One page for the bar to read: which screen it is on, and the shared props it draws from. */
function arrive(component: string, url: string, props: Record<string, unknown> = {}): Chrome {
    inertia.page = {
        component,
        url,
        props: {
            name: 'Test SNS',
            snsLogo: { color: '#336699', square: null, wide: null },
            auth: { user },
            enabledFeatures: allOn,
            unread: { friendRequests: 0, unreadMessages: 0, notifications: 0, groupTalks: 0 },
            ...props,
        },
    };

    return resolveChrome(component, inertia.page.props);
}

/** The bar's middle column, where every screen's name stands. */
function middle(): Element {
    const columns = [...(document.querySelector('header > div')?.children ?? [])];
    expect(columns).toHaveLength(3);

    return columns[1]!;
}

/** What's new is a hub, so the bar carries its title beside the mark. */
test("the bar carries the What's new title", () => {
    const chrome = arrive('dashboard', '/dashboard');

    const { container } = renderWithProviders(<TopNav chrome={chrome} />);

    expect(container.textContent?.includes("What's new")).toBe(true);
});

test("a guest's place top is the mark alone, ending in the way in rather than the menu", () => {
    const chrome = arrive('member/show', '/member/9', { auth: { user: null }, profile: { id: 9, name: 'Owner' } });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
    expect(screen.getByRole('link', { name: 'Log In' }).getAttribute('href')).toBe('/login');
    expect(screen.queryByRole('button', { name: 'Menu' })).toBeNull();
    expect(middle().textContent).toBe('');
    expect(document.querySelector('header')?.textContent).not.toContain('Owner');
    expect(document.querySelector('header')?.textContent).not.toContain('Test SNS');
});

test("a guest inside an author's place is told whose it is, and nothing in the bar opens it", () => {
    const author = { id: 9, name: 'Owner', imageUrl: null, avatarColor: null, isAi: false };

    for (const [component, url, props] of [
        ['diary/show', '/diary/3', { diary: { author } }],
        ['diary/list', '/diary/listMember/9', { owner: author, isOwner: false }],
    ] as const) {
        const chrome = arrive(component, url, { auth: { user: null }, ...props });

        renderWithProviders(<TopNav chrome={chrome} />);

        expect(document.querySelector('header')?.textContent, component).toContain('Owner');
        expect(screen.queryByRole('button', { name: 'Owner' }), component).toBeNull();
        expect(document.querySelector('header a[href*="9"]'), component).toBeNull();
        // The way in is drawn once more, unseen, to hold the column across from it; only one is a link.
        expect(screen.getAllByRole('link', { name: 'Log In' }), component).toHaveLength(1);
        expect(screen.queryByRole('button', { name: 'Menu' }), component).toBeNull();
        cleanup();
    }
});

/**
 * The bar carries no bell, no account control and no tab pair, the four labelled tabs below having
 * taken the moving about.
 */
test('the home bar is the site mark and the site name, and nothing else', () => {
    const chrome = arrive('home/issue', '/', {
        unread: { friendRequests: 0, unreadMessages: 0, notifications: 3, groupTalks: 0 },
    });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
    // Spoken, since the page's h1 is the issue's rather than the site's, but not a link.
    expect(middle().textContent).toBe('Test SNS');
    expect(middle().closest('[aria-hidden]')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Test SNS' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Notifications' })).toBeNull();
    expect(screen.queryByRole('link', { name: '3 unread notifications' })).toBeNull();
    expect(screen.queryByRole('link', { name: '%Communities%' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Account menu' })).toBeNull();
    // The way to the rest of the nav, and it says so in words.
    expect(screen.getByRole('button', { name: 'Menu' })).toBeTruthy();
});

test.each([
    ['home/issues', '/home/2026/08'],
    ['home/archive', '/home/2026/08/20'],
])('%s is the mark and the section name, unspoken beside the h1 that says it', (component, url) => {
    const chrome = arrive(component, url, { issue: { monthHref: '/home/2026/08' } });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
    expect(screen.queryByRole('link', { name: 'Test SNS' })).toBeNull();
    expect(screen.getByText('What happened').getAttribute('aria-hidden')).toBe('true');
    expect(screen.queryByRole('link', { name: 'What happened' })).toBeNull();
    expect(document.querySelector('header')?.textContent).not.toContain('›');
});

test('a hub is the mark and the section it stands on', () => {
    const chrome = arrive('community/list', '/groups/mine', { owner: user, isOwner: true });

    const { container } = renderWithProviders(<TopNav chrome={chrome} />);

    // The mark alone, so it is named rather than left to a site name that is not beside it.
    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
    expect(screen.queryByText('Test SNS')).toBeNull();
    expect(container.textContent).toContain('%Communities%');
    // The section title is a label, not a way to somewhere: the hub is the page being read.
    expect(screen.queryByRole('link', { name: '%Communities%' })).toBeNull();
    expect(document.querySelector('header')?.textContent).not.toContain('›');
});

test('a screen inside no place names its section as text, for a member too', () => {
    const chrome = arrive('timeline/tag', '/timeline/tag/ride', { tag: 'ride' });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByText('%Activity%').closest('[aria-hidden]')).toBeNull();
    expect(screen.queryByRole('link', { name: '%Activity%' })).toBeNull();
    expect(screen.getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/']);
});

test("a deep page inside a group names the group, as the way to the group's sections", () => {
    const chrome = arrive('group/topic/show', '/topics/3', {
        group: { id: 7, name: 'Cyclists', imageUrl: null },
    });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href')).toBe('/');
    expect(screen.getByRole('button', { name: 'Cyclists' }).getAttribute('aria-expanded')).toBe('false');
    expect(screen.queryByRole('link', { name: 'Cyclists' })).toBeNull();
    // Nothing sits between the mark and the name.
    expect(document.querySelector('header')?.textContent).not.toContain('›');
    // No back control: swipe, the browser and the mark are the ways out.
    expect(screen.queryByRole('link', { name: 'Back' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Back' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Menu' })).toBeTruthy();
});

test("a deep page inside another member's place names them, as the way to their sections", () => {
    const author = { id: 9, name: 'Owner', imageUrl: null, avatarColor: null, isAi: false };
    const chrome = arrive('diary/show', '/diary/3', { diary: { author } });

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('button', { name: 'Owner' }).getAttribute('aria-expanded')).toBe('false');
    expect(document.querySelector('header a[href="/member/9"]')).toBeNull();
    expect(document.querySelector('header')?.textContent).not.toContain('›');
});

test('a place top leaves the middle empty — no name over its own hero', () => {
    for (const [component, url, props] of [
        ['group/show', '/groups/7', { group: { id: 7, name: 'Cyclists', imageUrl: null } }],
        ['member/show', '/member/9', { profile: { id: 9, name: 'Owner' } }],
    ] as const) {
        const chrome = arrive(component, url, props);

        renderWithProviders(<TopNav chrome={chrome} />);

        expect(screen.getByRole('link', { name: 'Home' }).getAttribute('href'), component).toBe('/');
        expect(middle().textContent, component).toBe('');
        expect(screen.getByRole('button', { name: 'Menu' }), component).toBeTruthy();
        // Neither a heading nor a site name stands in for the one the hero gives.
        expect(document.querySelector('header [role="heading"], header h1, header h2'), component).toBeNull();
        expect(document.querySelector('header')?.textContent, component).not.toContain('Test SNS');
        cleanup();
    }
});

test("every screen's name stands in the one middle column, in the bar's heading type", () => {
    const owner = { id: 9, name: 'Owner', imageUrl: null, avatarColor: null, isAi: false };
    const names = [
        ['home/issue', '/', {}, 'Test SNS'],
        ['community/list', '/groups/mine', { owner: user, isOwner: true }, '%Communities%'],
        ['member/config/email', '/member/config/email', {}, 'Settings'],
        ['diary/list', '/diary/listMember/9', { auth: { user: null }, owner, isOwner: false }, 'Owner'],
    ] as const;
    const seen = names.map(([component, url, props, name]) => {
        renderWithProviders(<TopNav chrome={arrive(component, url, props)} />);
        const slot = middle();
        expect(slot.textContent, component).toBe(name);
        cleanup();

        return slot.className;
    });

    // Text names are one element in one class; a place a member may press is its own button, which
    // centers with its chevron, in the same type.
    expect(new Set(seen).size).toBe(1);
    renderWithProviders(<TopNav chrome={arrive('diary/list', '/diary/listMember/9', { owner, isOwner: false })} />);
    const place = middle();
    expect(place).toBe(screen.getByRole('button', { name: 'Owner' }));
    for (const type of headingVariants({ variant: 'bar' }).split(' ')) {
        expect(seen[0]!.split(' ')).toContain(type);
        expect(place.className.split(' ')).toContain(type);
    }
});

test('a form names where it sits without offering a way out of itself', () => {
    const chrome = arrive('member/config/email', '/member/config/email');

    const { container } = renderWithProviders(<TopNav chrome={chrome} />);

    expect(container.textContent).toContain('Settings');
    // No link stands beside an unsaved form.
    expect(screen.queryByRole('link', { name: 'Settings' })).toBeNull();
    expect(screen.getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/']);
});

test('a page that is nowhere leaves the mark standing alone', () => {
    const chrome = arrive('policy/show', '/terms');

    const { container } = renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getAllByRole('link').map((link) => link.getAttribute('href'))).toEqual(['/']);
    expect(container.textContent).not.toContain('›');
    // BrandMark is aria-hidden in both its arms, so a mark standing alone has whatever name is put
    // on the link and no other.
    expect(screen.getByRole('link', { name: 'Home' })).toBeTruthy();
    expect(screen.queryByRole('link', { name: 'Test SNS' })).toBeNull();
});

/** A sheet is a mode rather than a screen class, and it is left by its own ✕. */
test('a compose screen keeps the sheet header', () => {
    const chrome = arrive('diary/new', '/diary/new');

    renderWithProviders(<TopNav chrome={chrome} />);

    expect(screen.getByRole('link', { name: 'Close' })).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Menu' })).toBeNull();
});

test("a talk's bar offers its search before the menu", () => {
    const chrome = arrive('group/talk/index', '/groups/7/talk', { group: { id: 7, name: 'Cyclists', imageUrl: null } });

    renderWithProviders(<TopNav chrome={chrome} />);

    const find = screen.getByRole('link', { name: 'Search the talk' });
    expect(find.getAttribute('href')).toBe('/groups/7/talk/search');
    expect(find.compareDocumentPosition(screen.getByRole('button', { name: 'Menu' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(middle().textContent).toContain('Cyclists');
});
