import { expect, seed, test } from './fixtures';

test('the bottom tabs, and an entry in a list, open without fetching code', async ({ newMember }) => {
    const { page, id } = await newMember('Aki');
    const writer = await newMember('Ken');
    seed('friends-diaries', String(id), String(writer.id), '1');
    await page.setViewportSize({ width: 412, height: 839 });
    const code: string[] = [];
    page.on('request', (request) => {
        const { pathname } = new URL(request.url());
        if (/^\/build\/.*\.js$/.test(pathname)) {
            code.push(pathname);
        }
    });
    await page.goto('/diary/listFriend');
    // The page before it fetches ahead as well, while this one is waited for.
    code.length = 0;
    const known = () => page.evaluate(() => performance.getEntriesByType('resource').filter((entry) => entry.name.endsWith('.js')).length);
    // Fetched one after another, some seconds after the page: over when nothing more has come for a second.
    await expect(async () => {
        const before = await known();
        await page.waitForTimeout(1_000);
        expect(before).toBeGreaterThan(0);
        expect(await known()).toBe(before);
        expect(code.some((path) => path.includes('dashboard'))).toBe(true);
    }).toPass({ timeout: 20_000 });

    code.length = 0;
    await page.getByRole('main').getByRole('link', { name: 'A day out' }).click();
    await expect(page).toHaveURL(/\/diary\/\d+$/);
    for (const [name, address] of [['Groups', '/groups/mine'], ['Diaries', '/diary/list'], ['Notifications', '/notifications'], ['Home', '/']] as const) {
        await page.getByRole('navigation').getByRole('link', { name }).filter({ visible: true }).first().click();
        await expect(page).toHaveURL((url) => url.pathname === address);
        await expect(page.getByRole('main')).toBeVisible();
    }
    expect(code).toEqual([]);
});
