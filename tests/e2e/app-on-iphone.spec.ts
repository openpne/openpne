import type { Page } from '@playwright/test';
import { expect, newGroup, test } from './fixtures';

/** Runs in the page, before its scripts: the app on an iPhone's Home Screen, its share sheet a list of what it was given. */
function asAppOnIphone(): void {
    Object.defineProperties(navigator, {
        standalone: { value: true },
        userAgent: { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148' },
        canShare: { value: () => true },
        share: {
            value: async ({ files }: { files: File[] }) => {
                const texts = await Promise.all(files.map(async (file) => `${file.name}: ${await file.text()}`));
                document.documentElement.dataset.shared = texts.join();
            },
        },
    });
}

test('in the app on an iPhone an attachment goes to the share sheet, with the page still there', async ({ newMember }) => {
    const { page } = await newMember('Ines');
    await page.addInitScript(asAppOnIphone);

    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Minutes');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Attached.');
    await page.locator('input[type=file]').first().setInputFiles({ name: '議事録.txt', mimeType: 'text/plain', buffer: Buffer.from('all agreed') });
    await page.getByRole('button', { name: 'Post' }).click();

    await page.getByRole('link', { name: /議事録\.txt/ }).click();
    await expect(page.locator('html')).toHaveAttribute('data-shared', '議事録.txt: all agreed');
    await expect(page.getByRole('heading', { name: 'Minutes' })).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

/** Runs in the page, before its scripts: an iPhone whose keyboard comes up over the page, which is not panned to the field. */
function asIphoneWithKeyboard(): void {
    Object.defineProperty(navigator, 'userAgent', { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148' });
    const viewport = window.visualViewport!;
    const keyboard = () => (document.activeElement?.matches('textarea') ? 300 : 0);
    Object.defineProperty(viewport, 'height', { get: () => document.documentElement.clientHeight - keyboard() });
    for (const type of ['focusin', 'focusout']) {
        document.addEventListener(type, () => setTimeout(() => viewport.dispatchEvent(new Event('resize')), 100));
    }
}

test('on an iPhone the last message of a talk and of a direct message stays in sight above the keyboard', async ({ newMember }) => {
    const { page } = await newMember('Uma');
    const other = await newMember('Taro');
    await page.goto('/groups/edit');
    await page.getByLabel('Name').fill('Tide tables');
    await page.getByRole('button', { name: 'Create' }).click();
    await expect(page.getByRole('heading', { name: 'Tide tables' })).toBeVisible();
    const group = new URL(page.url()).pathname;

    await page.addInitScript(asIphoneWithKeyboard);
    await page.setViewportSize({ width: 390, height: 844 });
    for (const path of [`${group}/talk`, `/messages/${other.id}`]) {
        await page.goto(path);
        const field = page.getByLabel('Message', { exact: true });
        await field.fill('high water\n'.repeat(40));
        await page.getByRole('button', { name: 'Send' }).click();
        const last = page.getByRole('listitem').filter({ hasText: 'high water' });
        await expect(last).toBeVisible();

        // Opened anew: a reload would keep the place it was left at.
        await page.goto('/groups');
        await page.goto(path);
        // A window that scrolls under a header that stays is blurred there as a box would be (layout.ts, scrollersAtTheTop).
        expect(await page.evaluate(() => document.documentElement.scrollHeight - innerHeight)).toBe(0);
        const composer = page.locator('[data-composer]');
        const bottom = (of: typeof last) => of.evaluate((element) => element.getBoundingClientRect().bottom);
        const inSight = () => expect.poll(async () => (await bottom(last)) - (await composer.boundingBox())!.y).toBeLessThanOrEqual(0);
        // Playwright scrolls the box itself to press a field that is still moving, as this one is while the tabs come back.
        const still = () => composer.evaluate(async (element) => void (await Promise.allSettled(element.getAnimations().map(({ finished }) => finished))));
        for (let time = 0; time < 2; time++) {
            await still();
            await field.click();
            await expect.poll(() => bottom(composer)).toBeLessThanOrEqual(844 - 300);
            await inSight();
            await field.blur();
            await expect.poll(() => bottom(composer)).toBe(844);
            await inSight();
        }
    }
});

/**
 * What WebKit finds fixed at the top edge as a document opens (LocalFrameView::fixedContainerEdges: four pixels down in the middle,
 * whatever takes no press included, nearly as wide as the screen), marked, so that it can be told from one put there later.
 */
async function markTheTopEdge(page: Page): Promise<void> {
    expect(
        await page.evaluate(() => {
            const pressable = new CSSStyleSheet();
            pressable.replaceSync('* { pointer-events: auto !important; }');
            document.adoptedStyleSheets.push(pressable);
            let at = document.elementFromPoint(innerWidth / 2, 4);
            document.adoptedStyleSheets.pop();
            while (at !== null && !/fixed|sticky/.test(getComputedStyle(at).position)) at = at.parentElement;
            at?.setAttribute('data-top-edge', '');

            return at !== null && at.clientWidth >= innerWidth * 0.9;
        }),
    ).toBe(true);
}

test('in the app on an iPhone what is fixed under the clock as a document opens stays until it goes', async ({ newMember, newVisitor }) => {
    const member = await newMember('Vera');
    const talk = `/groups/${newGroup('Clock tower', member)}/talk`;

    const page = await newVisitor();
    await page.setViewportSize({ width: 390, height: 844 });
    await (await page.context().newCDPSession(page)).send('Emulation.setSafeAreaInsetsOverride', { insets: { top: 59, bottom: 34 } });
    const marked = page.locator('[data-top-edge]');

    await page.goto('/login');
    await markTheTopEdge(page);
    await page.locator('#email').fill(member.email);
    await page.locator('#password').fill(member.password);
    await page.locator('form').filter({ has: page.locator('#password') }).locator('[type=submit]').click();
    await expect(page.getByRole('navigation', { name: 'Navigation' })).toBeVisible();
    await expect(marked).toBeVisible();

    // As from a notification, and on to a form, which has a bar of its own.
    await page.goto(talk);
    await expect(page.getByLabel('Message', { exact: true })).toBeVisible();
    await markTheTopEdge(page);
    await page.getByRole('navigation', { name: 'Navigation' }).getByRole('link', { name: 'Diaries' }).click();
    await page.getByRole('link', { name: /^Write a diary/i }).click();
    await expect(page.getByLabel('Title')).toBeVisible();
    await expect(marked).toBeVisible();
});

// By its source WebKit stops looking at the first touch, which may come before the app has drawn anything.
test('in the app on an iPhone what is fixed under the clock is there before the app is drawn', async ({ newMember }) => {
    const { page } = await newMember('Vera');
    await page.setViewportSize({ width: 390, height: 844 });
    await (await page.context().newCDPSession(page)).send('Emulation.setSafeAreaInsetsOverride', { insets: { top: 59, bottom: 34 } });
    await page.route('**/build/**/*.js', (route) => route.fulfill({ contentType: 'text/javascript', body: '' }));

    await page.goto('/');
    await expect(page.locator('#app')).toBeEmpty();
    await markTheTopEdge(page);
});

test('in the app on an iPhone a field of the sign-in pages that is brought into sight is clear of the clock', async ({ newVisitor }) => {
    const page = await newVisitor();
    await page.setViewportSize({ width: 390, height: 300 });
    await (await page.context().newCDPSession(page)).send('Emulation.setSafeAreaInsetsOverride', { insets: { top: 59, bottom: 34 } });
    await page.goto('/login');
    const field = page.locator('#email');
    await field.focus();
    // As a browser does for a field it refuses to send, or one gone back to.
    await field.evaluate((element) => element.scrollIntoView({ block: 'start' }));
    const { y } = (await field.boundingBox())!;
    expect(y).toBeGreaterThanOrEqual(59);
    expect(y).toBeLessThan(100);
});
