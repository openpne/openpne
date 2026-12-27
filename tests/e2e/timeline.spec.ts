import type { Locator, Page } from '@playwright/test';
import { expect, seed, test } from './fixtures';

const REPLIES = 100;

const settled = (page: Page) => page.waitForTimeout(500);
const top = (row: Locator) => row.evaluate((element) => Math.round(element.getBoundingClientRect().top));

/** A thread is drawn a window at a time, so the browser's own scroll offset is not enough to come back by. */
async function readsAndComesBack(page: Page, thread: string, reply: (n: number) => Locator, earlier: Locator): Promise<void> {
    await page.goto(thread);
    await expect(reply(REPLIES)).toBeVisible();
    await expect(reply(REPLIES - 40)).toHaveCount(0);
    await earlier.click();
    await expect(reply(REPLIES - 79)).toBeVisible();

    await reply(30).evaluate((row) => row.scrollIntoView());
    await settled(page);
    const before = await top(reply(30));
    await page.reload();
    await expect.poll(() => top(reply(30))).toBe(before);

    await reply(30).getByRole('link').first().click();
    await expect(page).toHaveURL(/\/member\//);
    // The address changes a moment before the page is drawn, and nobody goes back from a page they have not seen.
    await expect(reply(30)).toHaveCount(0);
    await page.goBack();
    await expect(reply(30)).toBeInViewport();
    await settled(page);
    await expect(reply(30)).toBeInViewport();
}

test('a long thread opens at its newest replies, and reading further back survives a reload and Back', async ({ newMember }) => {
    const { page, id } = await newMember('Lee');
    const [post, replies] = seed<[number, number[]]>('thread', String(id), String(REPLIES));
    const row = (n: number) => page.locator(`#timeline-${replies[n - 1]}`);

    await readsAndComesBack(page, `/timeline/${post}`, row, page.getByRole('button', { name: 'Load earlier replies' }));

    await page.goto(`/timeline/${replies[49]}`);
    await expect(row(50)).toBeInViewport();
    await expect(row(REPLIES)).toHaveCount(0);

    await row(50).hover();
    await row(50).getByRole('button', { name: 'Delete' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(row(50)).toHaveCount(0);
    await expect(row(51)).toBeInViewport();

    // From an older part of the thread, a member who replies is brought to their own words.
    await page.getByLabel('Reply').fill('My own words');
    await page.getByRole('button', { name: 'Reply', exact: true }).click();
    await expect(page.getByRole('listitem').filter({ hasText: 'My own words' })).toBeInViewport();
});

test('the same on Classic, where a draft also stays when the reader goes down to the form', async ({ newMember }) => {
    const { page, id } = await newMember('Moon');
    const [post, replies] = seed<[number, number[]]>('thread', String(id), String(REPLIES));
    await page.goto('/member/config');
    await page.getByRole('radio', { name: /^Classic/ }).check();
    await page.getByRole('button', { name: 'Switch' }).click();
    await expect(page.getByRole('button', { name: 'Logout' })).toBeVisible();
    const row = (n: number) => page.locator(`.timeline-post-comment[data-timeline-id="${replies[n - 1]}"]`);

    await readsAndComesBack(page, `/timeline/${post}`, row, page.locator('.timeline-comment-loadmore').first());

    await page.locator('#timeline-reply-form textarea').fill('Half written');
    await page.locator('.timeline-comment-link').click();
    await expect(page.locator('#timeline-reply-form textarea')).toHaveValue('Half written');
    await expect(page.locator('#timeline-reply-form')).toBeInViewport();
});
