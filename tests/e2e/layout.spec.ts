import { expect, seed, signIn, test, type SignIn } from './fixtures';
import { unreadable } from './layout';

type Records = Record<'friend' | 'group' | 'topic' | 'event' | 'diary' | 'post' | 'message', number>;

// What site/seed.php wrote, as far as it is the same in every row.
const FRIEND = '週末だけ山に登っている会社員の佐藤さん';
const STRANGER = 'はじめましてよろしくお願いします田中です';
const GROUP = '写真とカメラと旅の思い出をゆっくり語り合うための大人の集まり';
const TOPIC = '次に集まる場所と持ち物についてみんなで決めるためのトピック';
const EVENT = '秋の紅葉を見ながらゆっくり歩いて写真を撮る日帰りの集まり';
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
    'the topics of a group': [(of) => `/groups/${of.group}/topics`, [FRIEND, TOPIC]],
    'a topic': [(of) => `/topics/${of.topic}`, [FRIEND, TOPIC]],
    'the events of all groups': [() => '/events', [GROUP, EVENT]],
    'the events of a group': [(of) => `/groups/${of.group}/events`, [FRIEND, EVENT]],
    'an event': [(of) => `/events/${of.event}`, [FRIEND, EVENT]],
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
// In one worker, so that the two share the rows: a site takes this seed once, as a group's name is its own.
test.describe.configure({ mode: 'default' });
let seeded: (SignIn & { records: Records }) | undefined;
const longNames = () => (seeded ??= seed<SignIn & { records: Records }>('long-names'));

test('every main screen can be read at every width, with long names on it', async ({ newVisitor }) => {
    test.setTimeout(120_000);
    const { records, ...reader } = longNames();
    const page = await newVisitor();
    await signIn(page, reader);

    for (const [screen, [path, texts]] of Object.entries(SCREENS)) {
        await page.goto(path(records));
        await expect(page.locator('main')).not.toBeEmpty();
        for (const width of WIDTHS) {
            await page.setViewportSize({ width, height: 800 });
            for (const text of texts) {
                await expect(page.getByText(text).filter({ visible: true }).first(), `${screen} at ${width}px`).toBeVisible();
            }
            expect.soft(await unreadable(page), `${screen} at ${width}px`).toEqual([]);
        }
    }
});

test('every main screen can be read on a phone whose text is set to twice the size', async ({ browser, contextOptions }) => {
    test.setTimeout(120_000);
    const { records, ...reader } = longNames();
    // Chromium heeds text-size-adjust on a mobile page alone.
    const context = await browser.newContext({ ...contextOptions, viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true });
    const page = await context.newPage();
    await signIn(page, reader);

    for (const [screen, [path, texts]] of Object.entries(SCREENS)) {
        await page.goto(path(records));
        await expect(page.locator('main')).not.toBeEmpty();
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
