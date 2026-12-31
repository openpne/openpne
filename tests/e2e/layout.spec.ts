import type { Page } from '@playwright/test';
import { coveredStops, goToTheEnd, inaccessible } from './accessibility';
import { expect, signIn, test } from './fixtures';
import { scrollersAtTheTop, unreadable } from './layout';
import { longNames, type Records } from './long-names';

// What site/seed.php wrote, as far as it is the same in every row.
const FRIEND = '週末だけ山に登っている会社員の佐藤さん';
const STRANGER = 'はじめましてよろしくお願いします田中です';
const ASSISTANT = '集まりの予定と持ち物を毎週まとめてお知らせする案内係';
const GROUP = '写真とカメラと旅の思い出をゆっくり語り合うための大人の集まり';
const TOPIC = '次に集まる場所と持ち物についてみんなで決めるためのトピック';
const EVENT = '秋の紅葉を見ながらゆっくり歩いて写真を撮る日帰りの集まり';
const PLAN = '山の上のロッジに泊まって星と朝焼けの写真を撮る週末の合宿';
const TODO = 'ロッジに電話して';
const DIARY = '朝早く起きて山に登り、下りてから温泉に入ってきた長い一日のこと';
const POST = '山頂に着きました';

/** Each screen's address, and what has to be on it for there to be anything to judge. */
const SCREENS: Record<string, [(of: Records) => string, string[]]> = {
    'the dashboard': [() => '/dashboard', [FRIEND, GROUP, DIARY, POST]],
    'the diary list': [() => '/diary/list', [FRIEND, DIARY]],
    'a diary entry': [(of) => `/diary/${of.diary}`, [FRIEND, DIARY]],
    'the diary form': [() => '/diary/new', []],
    'the timeline': [() => '/timeline', [FRIEND, POST]],
    'a timeline post': [(of) => `/timeline/${of.post}`, [FRIEND, POST]],
    'my groups': [() => '/groups/mine', [GROUP]],
    'the group search': [() => '/groups', [GROUP]],
    'group activity': [() => '/groups/recent', [GROUP, TOPIC, EVENT]],
    'a group': [(of) => `/groups/${of.group}`, [GROUP, TOPIC, EVENT]],
    'the members of a group': [(of) => `/groups/${of.group}/members`, [FRIEND]],
    'the talk of a group': [(of) => `/groups/${of.group}/talk`, [FRIEND, GROUP]],
    'the topics of all groups': [() => '/topics', [GROUP, TOPIC]],
    'the topics of a group': [(of) => `/groups/${of.group}/topics`, [FRIEND, ASSISTANT, TOPIC]],
    'a topic': [(of) => `/topics/${of.topic}`, [FRIEND, TOPIC]],
    'the events of all groups': [() => '/events', [GROUP, EVENT]],
    'the events of a group': [(of) => `/groups/${of.group}/events`, [FRIEND, ASSISTANT, EVENT]],
    'an event': [(of) => `/events/${of.event}`, [FRIEND, EVENT]],
    'the calendar of all groups': [() => '/calendar', [PLAN, GROUP]],
    'the calendar of a group': [(of) => `/groups/${of.group}/calendar`, [PLAN]],
    'what is to be done in all groups': [() => '/todo', [TODO, GROUP]],
    'the to-dos of a group': [(of) => `/groups/${of.group}/todo`, [TODO, '山の上のロッジ']],
    'a member': [(of) => `/member/${of.friend}`, [FRIEND, DIARY]],
    'my friends': [() => '/friend/list', [FRIEND]],
    'friend requests': [() => '/friend/requests', [STRANGER]],
    'the conversations': [() => '/messages', [FRIEND]],
    'a conversation': [(of) => `/messages/${of.friend}`, [FRIEND]],
    'the notifications': [() => '/notifications', [FRIEND, GROUP]],
    'the settings': [() => '/member/config', []],
    'the notification settings': [() => '/member/config/notifications', []],
    'the email address': [() => '/member/config/email', []],
    'a search': [() => `/search/topic?keyword=${encodeURIComponent('トピック')}`, [GROUP, TOPIC]],
};

// A desk zoomed to 400%, a small phone, a common one, a tablet, the narrowest width with the sidebar, and a desk.
const WIDTHS = [320, 360, 390, 768, 1024, 1440];

test.use({ locale: 'ja-JP' });
// One after the other: the first opens the dashboard while the rows are still the newest there.
test.describe.configure({ mode: 'default' });

async function drawn(page: Page): Promise<void> {
    await expect(page.locator('main')).not.toBeEmpty();
    await expect(page.getByText('エディターを読み込み中')).toBeHidden();
}

test('every main screen can be read at every width, with long names on it', async ({ newVisitor }) => {
    test.setTimeout(120_000);
    const { records, ...reader } = await longNames();
    const page = await newVisitor();
    await signIn(page, reader);

    for (const [screen, [path, texts]] of Object.entries(SCREENS)) {
        await page.goto(path(records));
        await drawn(page);
        for (const width of WIDTHS) {
            await page.setViewportSize({ width, height: 800 });
            for (const text of texts) {
                await expect(page.getByText(text).filter({ visible: true }).first(), `${screen} at ${width}px`).toBeVisible();
            }
            expect.soft(await unreadable(page), `${screen} at ${width}px`).toEqual([]);
        }
        expect.soft(await inaccessible(page), screen).toEqual([]);
    }
});

test('every main screen can be read on a phone whose text is set to twice the size, and none scrolls under the clock in a box', async ({ browser, contextOptions }) => {
    test.setTimeout(120_000);
    const { records, ...reader } = await longNames();
    // Chromium heeds text-size-adjust on a mobile page alone.
    const context = await browser.newContext({ ...contextOptions, viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true });
    const page = await context.newPage();
    await signIn(page, reader);

    for (const [screen, [path, texts]] of Object.entries(SCREENS)) {
        await page.goto(path(records));
        await drawn(page);
        expect.soft(await scrollersAtTheTop(page), `${screen}: what iOS would blur`).toEqual([]);
        expect.soft(await inaccessible(page, { inTheDark: true }), screen).toEqual([]);
        // Through the CSSOM, since the page's content security policy refuses a style element.
        await page.evaluate(() => {
            const sheet = new CSSStyleSheet();
            sheet.replaceSync('html { -webkit-text-size-adjust: 200% !important; }');
            document.adoptedStyleSheets.push(sheet);
        });
        for (const text of texts) {
            await expect(page.getByText(text).filter({ visible: true }).first(), screen).toBeVisible();
        }
        // Two characters: a preview that starts with its writer's name has less room left for the words.
        expect.soft(await unreadable(page, 2), screen).toEqual([]);
    }
    await context.close();
});

// The ones that carry more than the rest does: a composer or a bar over the end of the page, rows that act on their own.
const WALKED = ['the dashboard', 'a diary entry', 'the diary form', 'a timeline post', 'a topic', 'the talk of a group', 'the calendar of a group', 'a conversation', 'the settings'];

test('what the keyboard stands on is not hidden on a phone, going on or back', async ({ newVisitor }) => {
    test.setTimeout(120_000);
    const { records, ...reader } = await longNames();
    const page = await newVisitor();
    await signIn(page, reader);
    await page.setViewportSize({ width: 390, height: 520 });

    for (const screen of WALKED) {
        await page.goto(SCREENS[screen]![0](records));
        await drawn(page);
        expect.soft(await coveredStops(page, 40), `${screen}, going on`).toEqual([]);
        await goToTheEnd(page);
        expect.soft(await coveredStops(page, 40, 'Shift+Tab'), `${screen}, going back`).toEqual([]);
    }
});

test('every kind of search fits in one row on a computer', async ({ newVisitor }) => {
    const page = await newVisitor();
    await signIn(page, await longNames());
    await page.goto('/search');
    const tabs = page.getByRole('navigation', { name: '検索', exact: true }).getByRole('link');
    await expect(tabs).toHaveCount(9);
    expect(new Set(await tabs.evaluateAll((all) => all.map((tab) => tab.getBoundingClientRect().top))).size).toBe(1);
});
