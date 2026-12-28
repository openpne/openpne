import type { Page } from '@playwright/test';
import { expect, seed, test } from './fixtures';

/** Holds back the site's answer to a page until told to let it go, so that only what the browser had can be on the screen. */
async function hold(page: Page, address: string): Promise<() => void> {
    let go = () => {};
    const waited = new Promise<void>((resolve) => (go = resolve));
    await page.route(
        (url) => url.pathname === address,
        async (route) => {
            await waited;
            await route.continue().catch(() => {});
        },
    );

    return go;
}

test('a list seen a moment ago stands at once when it is opened again, and then says what is new', async ({ newMember }) => {
    const { page, id } = await newMember('Aki');
    const writer = await newMember('Ken');
    seed('friends-diaries', String(id), String(writer.id), '25', 'members');
    await page.goto('/diary/list');
    const entries = page.getByRole('main').getByRole('link', { name: 'A day out' });
    await expect(entries).toHaveCount(20);
    await entries.first().click();
    await expect(page).toHaveURL(/\/diary\/\d+$/);
    await page.waitForLoadState('networkidle');

    seed('friends-diaries', String(id), String((await newMember('Rin')).id), '3', 'members');
    const go = await hold(page, '/diary/list');
    await page.getByRole('link', { name: 'Diaries', exact: true }).first().click();
    await expect(page).toHaveURL(/\/diary\/list$/);
    await expect(entries).toHaveCount(20);
    const first = await entries.first().getAttribute('href');
    go();
    await expect(entries.first()).not.toHaveAttribute('href', String(first));

    // Goes on from the new first part, without leaving entries out or showing one twice.
    await page.getByRole('button', { name: 'Load more' }).click();
    // The other test's entries may stand in this list too.
    await expect.poll(() => entries.count()).toBeGreaterThanOrEqual(28);
    const addresses = await entries.evaluateAll((links) => links.map((link) => (link as HTMLAnchorElement).href));
    expect(new Set(addresses).size).toBe(addresses.length);
});

test('leaving a page before its answer came leaves the next page alone', async ({ newMember }) => {
    const { page, id } = await newMember('Mio');
    const writer = await newMember('Ken');
    seed('friends-diaries', String(id), String(writer.id), '2', 'members');
    await page.goto('/diary/list');
    const entry = page.getByRole('main').getByRole('link', { name: 'A day out' }).first();
    await entry.click();
    await expect(page).toHaveURL(/\/diary\/\d+$/);
    const address = page.url();
    const go = await hold(page, '/diary/list');
    await page.getByRole('link', { name: 'Diaries', exact: true }).first().click();
    await expect(page).toHaveURL(/\/diary\/list$/);
    await page.goBack();
    go();
    await expect(page).toHaveURL(address);
    await page.waitForLoadState('networkidle');
    await expect(page).toHaveURL(address);
    await expect(page.getByRole('heading', { level: 1, name: 'A day out' })).toBeVisible();
});
