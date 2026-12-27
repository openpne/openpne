import { devices, type Page, test as base } from '@playwright/test';
import { expect, seed, type SignIn, signIn, test } from './fixtures';

const { userAgent, isMobile, hasTouch } = devices['Pixel 7'];
const phone = { userAgent, isMobile, hasTouch, viewport: { width: 390, height: 844 } };
test.use(phone);

/** Of these the document leaves out the upper rows. */
const CUT = ['away', 'dated'];

type Talks = SignIn & { talks: { short: number; long: number; behind: number; away: number; dated: number } };

type Diaries = SignIn & { diaries: Record<'long' | 'untitled' | 'decorated' | 'carded' | 'pictured' | 'own', number> };

/** Keeps the scripts away until the function it answers with is called. */
async function holdScripts(page: Page): Promise<() => Promise<void>> {
    let release = () => {};
    const released = new Promise<void>((resolve) => (release = resolve));
    await page.route('**/build/assets/*.js', async (route) => {
        await released;
        await route.continue();
    });

    return async () => {
        release();
        await expect(page.locator('[data-first-screen]')).toHaveCount(0);
        // The talk's composer, or the form under a diary.
        await expect(page.locator('[data-composer] textarea, main form textarea').first()).toBeVisible();
        await page.waitForLoadState('networkidle');
    };
}

interface Drawn {
    what: string;
    box: number[];
    /** Not under a bar, nor so near one that a pixel decides. */
    inSight: boolean;
}

/** Every line of text and every picture on the screen, with where it stands and how it is drawn. */
async function drawn(page: Page): Promise<Drawn[]> {
    return page.evaluate(async () => {
        await document.fonts.ready;
        const seen: { what: string; box: number[]; inSight: boolean }[] = [];
        const main = document.querySelector('main')!;
        const top = document.querySelector('header')!.getBoundingClientRect().bottom;
        const foot = (document.querySelector('[data-composer], [data-first-composer]') ?? document.querySelector('[data-look^="bar:"]')!.closest('nav')!).getBoundingClientRect().top;
        const walker = document.createTreeWalker(document.querySelector('#app')!, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
        for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
            const element = node instanceof Element ? node : node.parentElement!;
            const picture = node instanceof HTMLImageElement || node instanceof SVGSVGElement;
            if ((!picture && !(node instanceof Text && node.data.trim() !== '')) || element.closest('.sr-only, [role="tooltip"], [aria-live]') !== null) {
                continue;
            }
            // Kept for a pointer over the row, or not a phone's.
            if (!element.checkVisibility({ opacityProperty: true, visibilityProperty: true }) || element.closest('textarea, [data-first-field]') !== null) {
                continue;
            }
            const range = document.createRange();
            range.selectNode(node);
            const boxes = picture ? [element.getBoundingClientRect()] : [...range.getClientRects()];
            const { color, fontSize, fontWeight, textDecorationLine } = getComputedStyle(element);
            const what = picture ? (node instanceof HTMLImageElement ? new URL(node.currentSrc || node.src).pathname : `icon ${element.innerHTML.replaceAll(/><\/\w+>|\/>/g, '>')}`) : (node as Text).data;
            // Each line by itself, as a long text ends far under the screen.
            boxes.forEach((box, line) => {
                if (box.width === 0) {
                    return;
                }
                seen.push({
                    what: [what, line, color, ...(picture ? [] : [fontSize, fontWeight, textDecorationLine])].join(' | '),
                    box: [box.left, box.top, box.width, box.height],
                    inSight: !main.contains(element) || (box.top > top + 2 && box.bottom < foot - 2),
                });
            });
        }

        return seen;
    });
}

/** What of the one in sight the other has not, at the same place: within a pixel, as a page scrolls by whole ones. */
const missing = (these: Drawn[], those: Drawn[]): Drawn[] =>
    these.filter(({ inSight, what, box }) => inSight && !those.some((other) => other.what === what && other.box.every((side, n) => Math.abs(side - box[n]!) <= 1)));

for (const [language, locale, colorScheme, sizes] of [
    ['en', 'en-US', 'light', [[390, 844], [800, 1280]]],
    ['ja', 'ja-JP', 'dark', [[390, 844], [320, 568]]],
] as const) {
    test.describe(() => {
        test.use({ locale, colorScheme });

        test(`what a phone shows of a talk before the scripts stands where the page then has it, ${language}, ${colorScheme}`, async ({ newVisitor }) => {
            const reader = seed<Talks>('talks', `Mika ${language}`);
            const page = await newVisitor();
            await signIn(page, reader);

            for (const [width, height] of sizes) {
                await page.setViewportSize({ width, height });
                for (const [name, talk] of Object.entries(reader.talks)) {
                    await test.step(`${name} at ${width}px`, async () => {
                        const release = await holdScripts(page);
                        await page.goto(`/groups/${talk}/talk`, { waitUntil: 'commit' });
                        await expect(page.locator('[data-first-screen]')).toBeVisible();
                        // Not the document's load, which may wait for the scripts.
                        await page.waitForFunction(() => [...document.images].every((image) => image.complete));
                        await expect(page.locator('html')).toHaveAttribute('lang', language);
                        const before = await drawn(page);
                        await release();
                        const after = await drawn(page);
                        await page.unroute('**/build/assets/*.js');

                        expect(before.filter(({ inSight }) => inSight).length).toBeGreaterThan(CUT.includes(name) ? 15 : 20);
                        expect(missing(before, after), 'drawn before the scripts, and not so by the page').toEqual([]);
                        if (CUT.includes(name)) {
                            return;
                        }
                        expect(missing(after, before), 'of the page, and not so before the scripts').toEqual([]);
                    });
                }
            }
        });
    });
}

for (const [language, locale, colorScheme, sizes] of [
    ['en', 'en-US', 'light', [[390, 844], [768, 1024]]],
    ['ja', 'ja-JP', 'dark', [[390, 844], [320, 568]]],
] as const) {
    test.describe(() => {
        test.use({ locale, colorScheme });

        test(`what a phone shows of a diary before the scripts stands where the page then has it, ${language}, ${colorScheme}`, async ({ newVisitor }) => {
            const reader = seed<Diaries>('diaries', `Mika ${language}`);
            const page = await newVisitor();
            await signIn(page, reader);

            for (const [width, height] of sizes) {
                await page.setViewportSize({ width, height });
                for (const [name, diary] of Object.entries(reader.diaries)) {
                    await test.step(`${name} at ${width}px`, async () => {
                        const release = await holdScripts(page);
                        await page.goto(`/diary/${diary}`, { waitUntil: 'commit' });
                        await expect(page.locator('[data-first-screen]')).toBeVisible();
                        await expect(page.locator('html')).toHaveAttribute('lang', language);
                        const before = await drawn(page);
                        await release();
                        const after = await drawn(page);
                        await page.unroute('**/build/assets/*.js');

                        expect(missing(before, after), 'drawn before the scripts, and not so by the page').toEqual([]);
                        const text = { long: 'Line 1\n', carded: 'It was a good', decorated: 'code', own: 'Short.' }[name] ?? 'We met at';
                        expect(before.some(({ what, inSight }) => inSight && what.includes(text))).toBe(true);
                        // What is left out is only ever under the last line drawn.
                        const bars = height - 60;
                        const end = Math.max(...before.filter(({ box }) => box[1]! < bars).map(({ box }) => box[1]! + box[3]!));
                        expect(missing(after.filter(({ box }) => box[1]! < end || box[1]! > bars), before), 'of the page down to there, and not so before the scripts').toEqual([]);
                    });
                }
            }
        });
    });
}

test('a first screen that has come by halves is not shown', async ({ newVisitor }) => {
    const reader = seed<Talks>('talks', 'Noa');
    const page = await newVisitor();
    await signIn(page, reader);
    await page.route('**/talk', async (route) => {
        const html = await (await route.fetch()).text();
        await route.fulfill({ contentType: 'text/html', body: html.slice(0, html.indexOf('data-first-composer') - 200) });
    });
    await page.goto(`/groups/${reader.talks.long}/talk`);

    await expect(page.locator('[data-first-screen]')).toHaveCount(1);
    await expect(page.locator('[data-first-screen]')).toBeHidden();
});

test('a diary opened at a comment, or read again, waits for the scripts', async ({ newVisitor }) => {
    const reader = seed<Diaries>('diaries', 'Aoi');
    const page = await newVisitor();
    await signIn(page, reader);
    const release = await holdScripts(page);
    for (const open of [() => page.goto(`/diary/${reader.diaries.long}#comment-1`, { waitUntil: 'commit' }), () => page.reload({ waitUntil: 'commit' })]) {
        await open();
        await page.waitForFunction(() => document.querySelector('#app + *') !== null);
        await expect(page.locator('[data-first-screen]')).toHaveCount(0);
        await page.evaluate(() => history.replaceState(null, '', location.pathname));
    }
    await release();
});

// Not the fixtures' page: that one fails on the very errors this is about.
base.use(phone);
base('a talk whose scripts could not be fetched says so in place of its first screen, and a computer waits for no first screen', async ({ page }) => {
    const reader = seed<Talks>('talks', 'Rei');
    await signIn(page, reader);

    await page.route('**/build/assets/*.js', (route) => route.abort());
    await page.goto(`/groups/${reader.talks.short}/talk`);
    await expect(page.locator('#did-not-load')).toBeVisible();
    await expect(page.locator('[data-first-screen]')).toHaveCount(0);
    await page.unroute('**/build/assets/*.js');

    await page.setViewportSize({ width: 1280, height: 800 });
    const release = await holdScripts(page);
    await page.goto(`/groups/${reader.talks.short}/talk`, { waitUntil: 'commit' });
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('[data-first-screen]')).toBeHidden();
    await release();
});
