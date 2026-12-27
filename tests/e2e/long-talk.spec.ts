import { expect, newGroup, seed, test } from './fixtures';

const MESSAGES = 160;

test('a talk read far back rests what is out of sight, and still finds it and keeps the place', async ({ newMember }) => {
    const { page, ...member } = await newMember('Nadia');
    const group = newGroup('Harbour log', member);
    seed('talk', String(group), String(member.id), String(MESSAGES));
    await page.goto(`/groups/${group}/talk`);

    const row = (n: number) => page.locator('[data-talk-message-id]').filter({ hasText: new RegExp(`Message no\\. ${n}(?!\\d)`) });
    const older = page.getByRole('button', { name: 'Load older messages' });
    await expect(row(MESSAGES)).toBeInViewport();
    for (const first of [111, 61, 11]) {
        const top = await row(first).evaluate((element) => {
            element.scrollIntoView();

            return element.getBoundingClientRect().top;
        });
        await older.dispatchEvent('click');
        await expect(row(Math.max(first - 50, 1))).toHaveCount(1);
        expect(Math.abs((await row(first).evaluate((element) => element.getBoundingClientRect().top)) - top)).toBeLessThan(2);
    }

    const far = row(MESSAGES - 30).locator('xpath=ancestor::*[@data-chat-part]');
    await expect(far).toHaveCSS('content-visibility', 'auto');
    await expect(row(MESSAGES - 30).getByRole('button', { name: 'Reply' })).toHaveCount(0);
    // Shift+Tab from the composer comes here.
    await expect(row(MESSAGES).getByRole('button', { name: 'Reply' })).toHaveCount(1);

    // The heights kept are the real ones.
    const box = page.locator('[data-page-box]');
    const length = () => box.evaluate((element) => element.scrollHeight);
    const rested = await length();
    const drawn = await page.addStyleTag({ content: '[data-chat-part] { content-visibility: visible !important }' });
    expect(await length()).toBe(rested);
    await drawn.evaluate((style) => (style as Element).remove());

    // The search of a script selects what it finds and, unlike the reader's own, does not go there.
    expect(await page.evaluate((words) => (window as unknown as { find: (words: string) => boolean }).find(words) && getSelection()?.toString(), `Message no. ${MESSAGES - 30}`)).toBe(`Message no. ${MESSAGES - 30}`);
    await row(MESSAGES - 30).evaluate((element) => element.scrollIntoView({ block: 'center' }));
    await expect(row(MESSAGES - 30).getByRole('button', { name: 'Reply' })).toHaveCount(1);

    // Another width gives the rows other heights, and the row in the middle stays there, back and forth.
    const middle = () => row(MESSAGES - 30).evaluate((element) => element.getBoundingClientRect().top - innerHeight / 2);
    await page.waitForTimeout(300);
    const before = await middle();
    for (const size of [{ width: 420, height: 800 }, { width: 1280, height: 720 }, { width: 420, height: 800 }, page.viewportSize()!]) {
        await page.setViewportSize(size);
        await expect(page.locator('[data-measuring]')).toHaveCount(0);
        await expect(row(MESSAGES - 30)).toBeInViewport();
    }
    expect(Math.abs((await middle()) - before)).toBeLessThan(2);
});
