import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    bottomNavSections,
    chromeRecedes,
    hasBottomNav,
    hasPlaceBar,
    headerOf,
    isHomeComponent,
    isPlaceTop,
    isSectionActive,
    NAV_SECTIONS,
    NO_CONTEXT_COMPONENTS,
    resolveChrome,
    TALK_ROOMS_HREF,
    visibleNavSections,
} from './member-chrome.ts';
import type { FeatureKey } from '../types/index.ts';

const allOn: Record<FeatureKey, boolean> = {
    diary: true,
    directMessage: true,
    timeline: true,
    group: true,
    groupTopic: true,
    groupEvent: true,
    groupTalk: true, groupCalendar: true, groupTodo: true,
    friend: true,
    mcp: true,
    reactions: true,
    block: true,
    uploadFile: true, stickers: true, polls: true,
};

const hrefs = (enabled: Record<FeatureKey, boolean>) => visibleNavSections(enabled, 'issue').map((section) => section.href);

test('every section shows while every unit is on', () => {
    assert.deepEqual(hrefs(allOn), NAV_SECTIONS.map((section) => section.href));
});

test('a section goes with its unit', () => {
    assert.equal(hrefs({ ...allOn, diary: false }).includes('/diary/list'), false);
    assert.equal(hrefs({ ...allOn, directMessage: false }).includes('/messages'), false);
    assert.equal(hrefs({ ...allOn, friend: false }).includes('/friend/list'), false);
    assert.equal(hrefs({ ...allOn, timeline: false }).includes('/timeline'), false);
    assert.equal(hrefs({ ...allOn, group: false }).includes('/groups/mine'), false);
    assert.equal(hrefs({ ...allOn, uploadFile: false, stickers: false }).includes('/files'), false);
});

test('the groups section lands on the joined list, where the badge it carries is explained', () => {
    // The badge counts groups with unread talk; only the joined list shows which ones.
    const groups = NAV_SECTIONS.find((section) => section.badge?.count === 'groupTalks');

    assert.equal(groups?.href, '/groups/mine');
    // Every group space still lights the entry up, joined list and browse alike.
    assert.deepEqual(groups?.match, ['/groups', '/topics', '/events']);
    // The sidebar's rooms nest under that same entry: they are what its badge is counting, and the
    // list's "view all" is the entry's own href.
    assert.equal(TALK_ROOMS_HREF, groups?.href);
});

test('the untoggleable sections survive every unit being off', () => {
    const allOff = Object.fromEntries(Object.keys(allOn).map((key) => [key, false])) as Record<FeatureKey, boolean>;

    // What's new leads the list with every unit off too: no unit owns it, and with nothing to
    // digest it still stands its welcome panel.
    assert.deepEqual(
        hrefs(allOff),
        ['/dashboard', '/notifications', '/search', '/member/config'],
        'The menu entries that no feature switches off changed: add yours to the list above, or give it a `feature`.',
    );
});

test('the groups section stays while only a board is off', () => {
    // Topics and events have no section of their own, so nothing here answers to them.
    assert.equal(hrefs({ ...allOn, groupTopic: false, groupEvent: false }).includes('/groups/mine'), true);
});

const bottomHrefs = (enabled: Record<FeatureKey, boolean>) => bottomNavSections(enabled, 'issue').map((section) => section.href);

test('the bottom bar is Home and three sections, and messages is not one of them', () => {
    // A word under each icon is what costs the fifth tab, and messages is the one dropped: the
    // drawer entry that already carries its count is where the number stays.
    assert.deepEqual(bottomHrefs(allOn), ['/', '/groups/mine', '/diary/list', '/notifications']);
});

test('a bottom tab goes with its unit', () => {
    assert.deepEqual(bottomHrefs({ ...allOn, group: false }), ['/', '/diary/list', '/notifications']);
    assert.deepEqual(bottomHrefs({ ...allOn, diary: false }), ['/', '/groups/mine', '/notifications']);
    // Switching messages off changes nothing here, the row never having carried it.
    assert.deepEqual(bottomHrefs({ ...allOn, directMessage: false }), bottomHrefs(allOn));
});

test('Home and notifications survive every unit being off', () => {
    const allOff = Object.fromEntries(Object.keys(allOn).map((key) => [key, false])) as Record<FeatureKey, boolean>;

    assert.deepEqual(bottomHrefs(allOff), ['/', '/notifications']);
});

test('the Home tab covers the front page and the issues, and nothing else', () => {
    const home = bottomNavSections(allOn, 'issue').find((section) => section.href === '/');

    assert.ok(home);
    for (const path of ['/', '/home/issues', '/home/2026/08/27']) {
        assert.equal(isSectionActive(home, path), true, path);
    }
    // The root is compared whole, so it claims neither a sibling section nor a path that merely
    // starts with the same letters.
    for (const path of ['/dashboard', '/diary/list', '/homex']) {
        assert.equal(isSectionActive(home, path), false, path);
    }
});

const tabHrefs = (component: string, enabledFeatures: Record<FeatureKey, boolean>, props: Record<string, unknown>) =>
    (resolveChrome(component, { enabledFeatures, ...props }).tabs ?? []).map((tab) => tab.href);

test('the diary hub offers the friend feed while friends are on', () => {
    assert.deepEqual(tabHrefs('diary/feed', allOn, { variant: 'recent' }), [
        '/diary/list',
        '/diary/listFriend',
        '/diary/listMember',
    ]);
});

test('a site whose home is the digest keeps the issue in the nav and the digest under Home', () => {
    const nav = visibleNavSections(allOn, 'whats_new');
    const issue = nav[0]!;
    assert.equal(issue.href, '/home/latest');
    assert.ok(!nav.some((section) => section.href === '/dashboard'));
    assert.deepEqual(nav.slice(1), visibleNavSections(allOn, 'issue').slice(1));

    const home = bottomNavSections(allOn, 'whats_new')[0]!;
    for (const path of ['/', '/dashboard']) {
        assert.equal(isSectionActive(home, path), true, path);
    }
    for (const path of ['/home/latest', '/home/issues', '/home/2026/08/27']) {
        assert.equal(isSectionActive(home, path), false, path);
        assert.equal(isSectionActive(issue, path), true, path);
    }

    assert.ok(isHomeComponent('dashboard', 'whats_new'));
    assert.ok(isHomeComponent('home/issue', 'whats_new'));
    assert.ok(!isHomeComponent('home/archive', 'whats_new'));
});

test('the context of the group digest follows the home setting', () => {
    const parent = (component: string, modernHome?: string) => resolveChrome(component, { enabledFeatures: allOn, modernHome }).context?.[0]?.href;
    assert.equal(parent('community/recent'), '/dashboard');
    assert.equal(parent('community/recent', 'whats_new'), '/');
});

test('the comment history lights none of the diary hub tabs', () => {
    const active = (variant: string) =>
        (resolveChrome('diary/feed', { enabledFeatures: allOn, variant }).tabs ?? []).filter((tab) => tab.active).map((tab) => tab.href);
    assert.deepEqual(active('commented'), []);
    assert.deepEqual(active('friends'), ['/diary/listFriend']);
    assert.deepEqual(active('search'), ['/diary/list']);
});

test('the diary hub drops the friend tab while friends are off', () => {
    // The friend lens goes with its unit; the hub and its remaining tabs stay.
    assert.deepEqual(tabHrefs('diary/feed', { ...allOn, friend: false }, { variant: 'recent' }), [
        '/diary/list',
        '/diary/listMember',
    ]);
});

const owner = { id: 1, name: 'Owner', imageUrl: '/f/1', avatarColor: '#123456', isAi: false };

const cyclists = { id: 7, name: 'Cyclists', imageUrl: null };

test("the owner's diary archive carries the same tab strip", () => {
    const props = { owner, isOwner: true };

    assert.equal(tabHrefs('diary/list', allOn, props).length, 3);
    assert.deepEqual(tabHrefs('diary/list', { ...allOn, friend: false }, props), ['/diary/list', '/diary/listMember']);
});

test('the group hub leads with the joined list on every tab', () => {
    const joinedFirst = ['/groups/mine', '/groups', '/topics', '/events', '/groups/saved'];

    assert.deepEqual(tabHrefs('community/list', allOn, { owner, isOwner: true }), joinedFirst);
    assert.deepEqual(tabHrefs('community/search', allOn, {}), joinedFirst);
    assert.deepEqual(tabHrefs('group/topic/recent', allOn, {}), joinedFirst);
    assert.deepEqual(tabHrefs('group/event/recent', allOn, {}), joinedFirst);
    assert.deepEqual(tabHrefs('group/saved', allOn, {}), joinedFirst);
});

test('each board tab goes with its own unit while the hub stays', () => {
    assert.deepEqual(tabHrefs('community/search', { ...allOn, groupTopic: false }, {}), ['/groups/mine', '/groups', '/events', '/groups/saved']);
    assert.deepEqual(tabHrefs('community/search', { ...allOn, groupEvent: false }, {}), ['/groups/mine', '/groups', '/topics', '/groups/saved']);
    assert.deepEqual(tabHrefs('community/search', { ...allOn, groupTopic: false, groupEvent: false, groupTalk: false }, {}), ['/groups/mine', '/groups']);
});

test("the mixed activity page is the digest's full list, not a hub tab", () => {
    const recent = resolveChrome('community/recent', { enabledFeatures: allOn });

    assert.equal(recent.mode, 'contextual');
    assert.equal(recent.tabs, undefined);
    assert.deepEqual(recent.context?.map((item) => item.href), ['/dashboard']);
});

const chrome = (component: string, props: Record<string, unknown>) =>
    resolveChrome(component, { enabledFeatures: allOn, ...props });

test('the joined tab carries the unread-talk count', () => {
    // The one tab whose rows explain the nav badge, so it repeats it.
    const tabs = chrome('community/search', {}).tabs ?? [];

    assert.deepEqual(
        tabs.map((tab) => tab.badge?.count),
        ['groupTalks', undefined, undefined, undefined, undefined],
    );
    // This phrase, with the live count, is the link's only announcement of the number — the digits
    // the pill prints are hidden — so it must exist and must be the nav's own wording.
    assert.equal(tabs[0]?.badge?.label.key, ':count %communities% with new talk messages');
});

test("What's new is a hub headed by the words its own nav entry carries", () => {
    const dashboard = chrome('dashboard', {});
    const entry = NAV_SECTIONS.find((section) => section.href === '/dashboard');

    assert.equal(dashboard.mode, 'section');
    assert.deepEqual(dashboard.title, { key: "What's new", replacements: undefined });
    // The h1 = nav label invariant, read off the registry rather than restated.
    assert.deepEqual(dashboard.title, entry?.label);
    // The diary shortcut it carried before it was a hub is still its action.
    assert.equal(dashboard.action?.href, '/diary/new');
});

test("as the home, What's new takes the bare frame and keeps its action", () => {
    const home = chrome('dashboard', { modernHome: 'whats_new' });

    assert.equal(home.mode, 'embedded');
    assert.equal(home.title, undefined);
    assert.equal(home.action?.href, '/diary/new');
    assert.equal(chrome('dashboard', { modernHome: 'issue' }).mode, 'section');
});

test('the dashboard action goes with the diary unit', () => {
    assert.equal(resolveChrome('dashboard', { enabledFeatures: { ...allOn, diary: false } }).action, undefined);
});

test('home takes the site-name header', () => {
    // What's new is a hub, and so is a dated issue: a page of its month's section.
    assert.ok(isHomeComponent('home/issue', 'issue'));
    assert.ok(!isHomeComponent('home/archive', 'issue'));
    assert.ok(!isHomeComponent('dashboard', 'issue'));
    assert.ok(!isHomeComponent('diary/feed', 'issue'));
    assert.ok(NO_CONTEXT_COMPONENTS.includes('home/issue'));
});

test('the current issue takes the bare frame: its masthead is the page', () => {
    // No registry entry at all — the frame's defaults, and no heading of the chrome's own, because
    // the issue's masthead is the h1.
    assert.deepEqual(resolveChrome('home/issue', {}), { mode: 'embedded', width: 'standard', gap: '4' });
    assert.ok(NO_CONTEXT_COMPONENTS.includes('home/issue'));
});

test('a month of issues and a past day are titled as a hub alike', () => {
    for (const component of ['home/issues', 'home/archive']) {
        for (const modernHome of ['issue', 'whats_new'] as const) {
            const chrome = resolveChrome(component, { enabledFeatures: allOn, modernHome, issue: { monthHref: '/home/2026/08' } });

            assert.equal(chrome.mode, 'section', component);
            assert.deepEqual(chrome.title, { key: 'What happened', replacements: undefined }, component);
            // Its band steps to its neighbours either side, so it has no context.
            assert.equal(chrome.context, undefined, component);
            assert.ok(NO_CONTEXT_COMPONENTS.includes(component), component);
            assert.deepEqual(
                headerOf(chrome, { component, home: modernHome, guest: false }),
                { type: 'title', label: { key: 'What happened', replacements: undefined }, hub: true },
                `${component} ${modernHome}`,
            );
        }
    }
});

test('a community-scoped page is scoped to the group, in the section it stands in', () => {
    const group = { id: 7, name: 'Cyclists', imageUrl: '/f/7', color: 'green' };
    const openSections = { talk: true, calendar: true, todo: true, topic: true, event: false };

    assert.deepEqual(chrome('group/topic/index', { group, canPost: true, openSections }).scope, {
        kind: 'group',
        id: 7,
        name: 'Cyclists',
        imageUrl: '/f/7',
        color: 'green',
        section: 'topic',
        open: openSections,
    });
    // The image is optional data, not an optional field: a group without one still scopes.
    assert.equal(chrome('community/members', { group: { ...group, imageUrl: null } }).scope?.imageUrl, null);
});

test('a page that does not say which boards are open offers none of them', () => {
    const scope = chrome('community/members', { group: cyclists }).scope;

    assert.equal(scope?.kind, 'group');
    assert.deepEqual(scope?.kind === 'group' ? scope.open : null, { talk: false, calendar: false, todo: false, topic: false, event: false });
});

test("another member's list is scoped to that member", () => {
    assert.deepEqual(chrome('diary/list', { owner, isOwner: false }).scope, {
        kind: 'member',
        id: 1,
        name: 'Owner',
        imageUrl: '/f/1',
        avatarColor: '#123456',
        isAi: false,
        section: 'diary',
    });
});

test("the viewer's own hub has no scope", () => {
    // The hub names its section and no place: the viewer is not somewhere else.
    const hub = chrome('diary/list', { owner, isOwner: true });

    assert.equal(hub.mode, 'section');
    assert.equal(hub.scope, undefined);
});

/**
 * Every screen the registry classifies as a form. The flag is a behavior contract — chrome that
 * stays put while the reader works through the screen — so the set is enumerated here rather than
 * sampled: a screen joining or leaving it is a UX decision, not an implementation detail.
 */
const FORM_SCREENS: Record<string, Record<string, unknown>> = {
    'diary/new': {},
    'diary/edit': { diary: { id: 3, label: 'Draft' } },
    'timeline/new': {},
    'community/edit': { group: cyclists },
    'group/topic/edit': { group: cyclists, topic: null },
    'group/event/edit': { group: cyclists, event: null },
    'message/edit': {},
    'message/new': {},
    'member/avatar': {},
    'member/edit-profile': {},
    'member/config/email': {},
    'member/config/password': {},
    'member/config/mfa': {},
    'member/config/recovery-codes': {},
    'member/config/connect-ai': {},
    'member/config/devices': {},
    'member/config/notifications': {},
    'member/config/withdrawal': {},
    // Full-page confirmations and an invitation: no draft to lose, but the same "finish it or leave"
    // screen, so the chrome holds still for them too.
    'block/add': {},
    'block/remove': {},
    'friend/link': {},
    'member/invite': {},
};

/**
 * Every screen the registry classifies as a compose sheet, enumerated for the same reason
 * FORM_SCREENS is: joining or leaving the set is a UX decision, not an implementation detail. Every
 * entry is also a FORM_SCREEN.
 */
const COMPOSE_SCREENS: Record<string, Record<string, unknown>> = {
    'diary/new': {},
    'diary/edit': { diary: { id: 3, label: 'Draft' } },
    'timeline/new': {},
    'group/topic/edit': { group: cyclists, topic: null },
    'group/event/edit': { group: cyclists, event: null },
    'message/edit': {},
    // The one that submits nothing: picking a recipient is a navigation into their conversation.
    'message/new': {},
};

/**
 * Every screen the registry classifies as a conversation — a room someone stays in, reading and
 * writing in the same place. Enumerated for the same reason the two sets above are: below lg these
 * lose the bottom bar and stop receding, so joining or leaving the set is a UX decision.
 */
const CONVERSATION_SCREENS: Record<string, Record<string, unknown>> = {
    'group/talk/index': { group: cyclists },
    'message/conversation/index': { counterpart: owner },
};

test('a conversation leaves the bottom bar to the shell and keeps its chrome still', () => {
    for (const [component, props] of Object.entries(CONVERSATION_SCREENS)) {
        const room = chrome(component, props);

        assert.equal(room.conversation, true, component);
        assert.equal(hasBottomNav(room), false, component);
        assert.equal(chromeRecedes(room), false, component);
        // Not a sheet: the bar keeps the room it names, and nothing floats over a composer that is
        // already on screen.
        assert.ok(!room.compose, component);
        assert.ok(!room.form, component);
        assert.notEqual(room.scope, undefined, component);
        assert.equal(room.action, undefined, component);
    }
});

test('the withdrawn bucket names itself, since it has no member to be scoped to', () => {
    // Every departed member's messages collapse into one conversation, so there is no member for the
    // header to name — the heading carries who it is with instead.
    const bucket = chrome('message/conversation/index', { counterpart: null });

    assert.equal(bucket.conversation, true);
    assert.equal(bucket.scope, undefined);
    assert.deepEqual(bucket.title, { key: '%Withdrawn_member%', replacements: undefined });
    assert.notEqual(bucket.context, undefined);
});

test('an ordinary page keeps the bottom bar and lets its chrome recede', () => {
    for (const component of ['dashboard', 'notifications/index', 'group/show', 'group/topic/index']) {
        const page = chrome(component, { group: cyclists, canPost: true });

        assert.equal(hasBottomNav(page), true, component);
        assert.equal(chromeRecedes(page), true, component);
    }
});

test('a compose screen is a form with no floating action', () => {
    for (const [component, props] of Object.entries(COMPOSE_SCREENS)) {
        const sheet = chrome(component, props);

        assert.equal(sheet.compose, true, component);
        assert.equal(sheet.form, true, component);
        // The sheet has no bottom bar to float above, and its actions live in the sheet header.
        assert.equal(hasBottomNav(sheet), false, component);
        assert.equal(sheet.action, undefined, component);
    }
});

test('a form outside the compose set keeps the ordinary bar', () => {
    // community/edit is the near miss: the create/edit form shares its component with group
    // settings, which is a settings screen and keeps the ordinary header.
    for (const [component, props] of Object.entries(FORM_SCREENS)) {
        if (component in COMPOSE_SCREENS) {
            continue;
        }
        assert.ok(!chrome(component, props).compose, component);
    }
});

test('a form keeps its context but takes no scope', () => {
    // A form opens no sections, so its header names its context as text.
    for (const [component, props] of Object.entries(FORM_SCREENS)) {
        const form = chrome(component, props);

        assert.equal(form.form, true, component);
        assert.equal(form.scope, undefined, component);
        // The entry points classified as having no context name nothing; every other form names its context.
        if (!NO_CONTEXT_COMPONENTS.includes(component)) {
            assert.ok((form.context?.length ?? 0) > 0, component);
        }
    }
});

const MESSAGES_LABEL = { key: 'Messages', replacements: undefined };

test('the messages entry counts conversations and lands where they are listed', () => {
    // The badge is the room-list reading: how many people are waiting, not how many rows.
    const messages = NAV_SECTIONS.find((section) => section.badge?.count === 'unreadMessages');

    assert.equal(messages?.href, '/messages');
    assert.equal(messages?.badge?.label.key, ':count conversations with new messages');
    // The mailbox URLs stay OpenPNE 3's and redirect here, so the bare prefix lights the entry for
    // both.
    assert.deepEqual(messages?.match, ['/message']);
});

test('a message-scoped screen names the conversation list as its context', () => {
    // The four boxes are gone from Modern, leaving one parent for the draft form and the withdrawn
    // bucket to return to.
    assert.deepEqual(chrome('message/edit', {}).context, [{ href: '/messages', label: MESSAGES_LABEL }]);
    assert.deepEqual(chrome('message/new', {}).context, [{ href: '/messages', label: MESSAGES_LABEL }]);
    assert.deepEqual(chrome('message/conversation/index', { counterpart: null }).context, [
        { href: '/messages', label: MESSAGES_LABEL },
    ]);
});

test('the Messages hub starts a message the way every other hub starts its own thing', () => {
    const hub = chrome('message/conversations/index', {});

    assert.equal(hub.mode, 'section');
    assert.deepEqual(hub.title, MESSAGES_LABEL);
    assert.equal(hub.action?.href, '/messages/new');
    assert.equal(hub.tabs, undefined);
});

test('the lists of rooms and of conversations lead to the search of what is said in them', () => {
    const rooms = (features: Partial<Record<FeatureKey, boolean>>, isOwner: boolean) =>
        chrome('community/list', { owner, isOwner, enabledFeatures: { ...allOn, ...features } }).find?.href;

    assert.equal(chrome('message/conversations/index', {}).find?.href, '/search/message');
    assert.equal(rooms({}, true), '/search/talk');
    assert.equal(rooms({ groupTalk: false }, true), undefined);
    assert.equal(rooms({}, false), undefined);
});

/**
 * Where the header says a member is standing, enumerated rather than sampled: a screen resolving to
 * the wrong place would carry the reader out of the space they are in.
 */
const GROUP_PLACES: { component: string; props: Record<string, unknown>; section: string }[] = [
    { component: 'group/talk/index', props: { group: cyclists }, section: 'talk' },
    { component: 'group/talk/search', props: { group: cyclists }, section: 'talk' },
    { component: 'group/topic/index', props: { group: cyclists, canPost: false }, section: 'topic' },
    { component: 'group/topic/show', props: { group: cyclists }, section: 'topic' },
    { component: 'group/event/index', props: { group: cyclists, canPost: false }, section: 'event' },
    { component: 'group/event/show', props: { group: cyclists }, section: 'event' },
    { component: 'group/event/members', props: { group: cyclists, event: { id: 3, name: 'Ride' } }, section: 'event' },
    { component: 'community/members', props: { group: cyclists }, section: 'members' },
    { component: 'community/manage', props: { group: cyclists }, section: 'members' },
    { component: 'community/pending', props: { group: cyclists }, section: 'members' },
];

const header = (component: string, props: Record<string, unknown>, guest = false) =>
    headerOf(resolveChrome(component, { enabledFeatures: allOn, ...props }), { component, home: 'issue', guest });

test('every screen inside a group heads with the group and the section it stands in', () => {
    for (const { component, props, section } of GROUP_PLACES) {
        const answer = header(component, props);

        assert.equal(answer.type, 'place', component);
        assert.equal(answer.type === 'place' && answer.scope.kind === 'group' ? `${answer.scope.id}:${answer.scope.section}` : null, `7:${section}`, component);
        // The bar names the group on its own, so the registry keeps no context naming it a second time.
        assert.equal(resolveChrome(component, { enabledFeatures: allOn, ...props }).context, undefined, component);
        assert.ok(!NO_CONTEXT_COMPONENTS.includes(component), component);
        assert.ok(hasPlaceBar(header(component, props)), component);
    }
});

test('a form inside a group is titled by its context rather than opening the place', () => {
    assert.deepEqual(header('community/edit', { group: cyclists }), { type: 'title', label: 'Cyclists', hub: false });
    assert.equal(header('group/topic/edit', { group: cyclists, topic: null }).type, 'title');
});

test("home names the site, a place's top names nothing, and neither stands a place bar", () => {
    for (const [component, props, type] of [
        ['home/issue', {}, 'brand'],
        ['dashboard', {}, 'brand'],
        ['group/show', { group: cyclists }, 'none'],
        ['member/show', { profile: owner }, 'none'],
    ] as const) {
        const home = component === 'dashboard' ? 'whats_new' : 'issue';
        const page = resolveChrome(component, { enabledFeatures: allOn, modernHome: home, ...props });

        assert.deepEqual(headerOf(page, { component, home, guest: false }), { type }, component);
        assert.ok(!hasPlaceBar(headerOf(page, { component, home, guest: false })), component);
    }
});

test('a hub is titled by its own name, kept from assistive technology, and stands the place bar too', () => {
    for (const [component, props, key] of [
        ['message/conversations/index', {}, 'Messages'],
        ['notifications/index', {}, 'Notifications'],
        ['home/issues', {}, 'What happened'],
        ['home/archive', { issue: { monthHref: '/home/2026/08' } }, 'What happened'],
        ['dashboard', {}, "What's new"],
        ['diary/feed', { variant: 'all' }, '%Diaries%'],
        ['community/search', {}, '%Communities%'],
        ['timeline/index', {}, '%Activity%'],
        ['friend/requests', {}, '%Friends%'],
        ['member/search', {}, 'Search'],
        ['search/index', { kind: 'diary', keyword: '' }, 'Search'],
        ['upload-file/index', {}, 'Files'],
        ['member/config', {}, 'Settings'],
    ] as const) {
        assert.deepEqual(header(component, props), { type: 'title', label: { key, replacements: undefined }, hub: true }, component);
        assert.ok(hasPlaceBar(header(component, props)), component);
    }
});

/** The member-scoped screens, enumerated for the same reason as the group's. */
const MEMBER_PLACES: { component: string; props: Record<string, unknown>; section: string | null }[] = [
    { component: 'diary/list', props: { owner, isOwner: false }, section: 'diary' },
    { component: 'diary/show', props: { diary: { author: owner } }, section: 'diary' },
    { component: 'timeline/member', props: { owner, isOwner: false }, section: 'timeline' },
    { component: 'timeline/show', props: { post: { author: owner } }, section: 'timeline' },
    { component: 'community/list', props: { owner, isOwner: false }, section: 'groups' },
    { component: 'friend/list', props: { owner, isOwner: false }, section: 'friends' },
    { component: 'message/conversation/index', props: { counterpart: owner }, section: null },
];

test("every screen inside another member's place heads with that member and the section it stands in", () => {
    for (const { component, props, section } of MEMBER_PLACES) {
        const answer = header(component, props);

        assert.deepEqual(
            answer.type === 'place' && answer.scope.kind === 'member' ? [answer.scope.id, answer.scope.section, answer.pressable] : answer.type,
            [1, section, true],
            component,
        );
        assert.equal(resolveChrome(component, { enabledFeatures: allOn, ...props }).context, undefined, component);
        assert.ok(hasPlaceBar(header(component, props)), component);
    }
});

test('a guest is told whose place it is and given nothing to press', () => {
    for (const [component, props] of [
        ['diary/show', { diary: { author: owner } }],
        ['diary/list', { owner, isOwner: false }],
    ] as const) {
        const answer = header(component, props, true);

        assert.equal(answer.type === 'place' ? `${answer.scope.name}:${answer.pressable}` : answer.type, 'Owner:false', component);
    }
});

test("a guest's place top, hub and site policy head as a member's do", () => {
    for (const [component, props] of [
        ['member/show', { profile: owner }],
        ['diary/feed', { variant: 'all' }],
        ['policy/show', { kind: 'terms' }],
    ] as const) {
        assert.deepEqual(header(component, props, true), header(component, props), component);
    }
    assert.deepEqual(header('member/show', { profile: owner }, true), { type: 'none' });
});

test('a page that IS the place answers no name', () => {
    // The place's own hero names it directly below, so a name in the header would say it twice in 60px.
    for (const [component, props] of [
        ['group/show', { group: cyclists }],
        ['member/show', { profile: owner }],
    ] as const) {
        assert.equal(isPlaceTop(component), true);
        assert.deepEqual(header(component, props), { type: 'none' });
        assert.ok(NO_CONTEXT_COMPONENTS.includes(component));
        assert.ok(!isHomeComponent(component, 'issue'));
        assert.equal(resolveChrome(component, { enabledFeatures: allOn, ...props }).scope, undefined);
    }
    assert.equal(isPlaceTop('group/talk/index'), false);
    assert.equal(isPlaceTop('dashboard'), false);
});

test('a screen inside no place is titled by the last item of its context instead of claiming home', () => {
    // A header saying "you are at home" on a screen that is inside nothing would be false.
    const tag = { type: 'title', label: { key: '%Activity%', replacements: undefined }, hub: false };

    assert.deepEqual(header('timeline/tag', { tag: 'ride' }), tag);
    assert.deepEqual(header('timeline/tag', { tag: 'ride' }, true), tag);
    assert.ok(hasPlaceBar(header('timeline/tag', { tag: 'ride' })));
});

test('a form is titled by its context and never opens a place, in the place bar too', () => {
    // The group edit form is the sharp case: the same word as a place, and still not a way into it.
    assert.deepEqual(header('member/config/email', {}), { type: 'title', label: { key: 'Settings', replacements: undefined }, hub: false });

    for (const [component, props] of Object.entries(FORM_SCREENS)) {
        const answer = header(component, props);
        const context = chrome(component, props).context;

        assert.equal(answer.type, context ? 'title' : 'none', component);
        assert.equal(hasPlaceBar(answer), context !== undefined, component);
    }
});

test('a screen that is nowhere and has no context leaves the mark standing alone, with no place bar', () => {
    assert.deepEqual(header('policy/show', { kind: 'terms' }), { type: 'none' });
    assert.ok(!hasPlaceBar(header('policy/show', { kind: 'terms' })));
});

test('the screens with no nav entry of their own name the screen that links to them', () => {
    assert.deepEqual(chrome('block/list', {}).context, [{ href: '/member/config', label: { key: 'Settings', replacements: undefined } }]);
    assert.deepEqual(chrome('member/invite', {}).context, [
        { href: '/member/search', label: { key: 'Search members', replacements: undefined } },
    ]);
});

test('the search tabs carry what was typed from one kind to the next, members included', () => {
    const searchKinds = ['diary', 'group'];
    const tabs = (component: string, props: Record<string, unknown>) =>
        chrome(component, { searchKinds, ...props }).tabs?.map((tab) => [tab.href, tab.active]);

    assert.deepEqual(tabs('search/index', { kind: 'group', keyword: '抹茶 & 煎茶' }), [
        [`/search/diary?keyword=${encodeURIComponent('抹茶 & 煎茶')}`, false],
        [`/search/group?keyword=${encodeURIComponent('抹茶 & 煎茶')}`, true],
        [`/member/search?name=${encodeURIComponent('抹茶 & 煎茶')}`, false],
    ]);
    assert.deepEqual(tabs('member/search', { criteria: { name: 'rin' } }), [
        ['/search/diary?keyword=rin', false],
        ['/search/group?keyword=rin', false],
        ['/member/search?name=rin', true],
    ]);
    assert.deepEqual(tabs('member/search', { criteria: { name: '' } }), [
        ['/search/diary', false],
        ['/search/group', false],
        ['/member/search', true],
    ]);
});

test('member search offers the invitation only while members may invite', () => {
    assert.equal(chrome('member/search', { canInvite: true }).action?.href, '/invite');
    assert.equal(chrome('member/search', { canInvite: false }).action, undefined);
    assert.equal(chrome('member/search', {}).action, undefined);
});

test('the retired mailbox screens are gone from the registry', () => {
    // Their routes redirect into chat now; a registry entry left behind would be chrome for a page
    // that no longer renders.
    for (const component of ['message/index', 'message/show', 'message/compose']) {
        assert.deepEqual(chrome(component, {}), { mode: 'embedded', width: 'standard', gap: '4' }, component);
    }
});

test('the timeline offers its friends lens while the friend unit is on, and no lone tab without it', () => {
    const tabs = (variant: string, friend: boolean) =>
        chrome('timeline/index', { variant, enabledFeatures: { ...allOn, friend } }).tabs?.map(({ href, active }) => [href, active]);

    assert.deepEqual(tabs('all', true), [['/timeline', true], ['/timeline/friend', false]]);
    assert.deepEqual(tabs('friends', true), [['/timeline', false], ['/timeline/friend', true]]);
    assert.equal(tabs('all', false), undefined);
});

test('the timeline write action follows the posting switch', () => {
    assert.equal(chrome('timeline/index', { canPost: true }).action?.href, '/timeline/new');
    assert.equal(chrome('timeline/index', { canPost: false }).action, undefined);
    assert.equal(chrome('timeline/member', { owner, isOwner: true, canPost: false }).action, undefined);
    // A page that says nothing about posting keeps the action, as before the switch existed.
    assert.equal(chrome('timeline/index', {}).action?.href, '/timeline/new');
});

test('the menu and the bottom bar stand as the administrator arranged them, without what is off', () => {
    const link = { id: 'link-1', shown: true, label: 'Home', url: 'https://example.com/', icon: 'map' };
    const left = ['calendar', 'todo', 'timeline', 'friends', 'messages', 'search', 'files', 'settings'].map((id) => ({ id, shown: false }));
    const menu = {
        entries: [...left, { id: 'groups', shown: true }, link, { id: 'diary', shown: false }, { id: 'otherHome', shown: true }, { id: 'notifications', shown: true }],
        bar: ['diary', 'link-1', 'home', 'groups'],
    };

    assert.deepEqual(
        visibleNavSections(allOn, 'issue', menu).map(({ href, text }) => text ?? href),
        ['/groups/mine', 'Home', '/dashboard', '/notifications'],
    );
    assert.equal(visibleNavSections(allOn, 'whats_new', menu)[2]?.href, '/home/latest');
    // A section the server does not name, as one a site's own source adds, is not lost.
    assert.equal(visibleNavSections(allOn, 'issue', { ...menu, entries: menu.entries.filter(({ id }) => id !== 'files') }).at(-1)?.id, 'files');
    // A tab may be out of the menu, and still goes with its unit.
    assert.deepEqual(bottomNavSections(allOn, 'issue', menu).map(({ href }) => href), ['/diary/list', 'https://example.com/', '/', '/groups/mine']);
    assert.deepEqual(bottomNavSections({ ...allOn, diary: false }, 'issue', menu).map(({ id }) => id), ['link-1', 'home', 'groups']);
    // Home may be left out, but a bar is never empty.
    assert.deepEqual(bottomNavSections(allOn, 'issue', { ...menu, bar: ['diary'] }).map(({ id }) => id), ['diary']);
    assert.deepEqual(bottomNavSections({ ...allOn, diary: false }, 'issue', { ...menu, bar: ['diary'] }).map(({ id }) => id), ['home']);
});
