import { coveredStops, goToTheEnd, inaccessible } from './accessibility';
import { expect, test } from './fixtures';
import { longNames } from './long-names';

test('the admin screens hold to what a program can judge, and hide nothing the keyboard stands on', async ({ newAdministrator }) => {
    test.setTimeout(120_000);
    // Rows for the lists of members, groups, posts and files.
    await longNames();
    const { page } = await newAdministrator('Zora');
    const links = page.getByRole('navigation', { name: 'Menu' }).getByRole('link');
    await expect(links.first()).toBeVisible();
    const paths = (list: typeof links) => list.evaluateAll((links) => links.map((link) => (link as HTMLAnchorElement).pathname).filter((path) => path.startsWith('/admin')));
    const addresses = await paths(links);
    await page.goto('/admin/settings');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    addresses.push(...(await paths(page.getByRole('main').getByRole('link'))));

    let screens = 0;
    for (const address of new Set(addresses)) {
        await page.goto(address);
        screens++;
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        for (const width of [1280, 390]) {
            await page.setViewportSize({ width, height: 800 });
            expect.soft(await inaccessible(page, { inTheDark: width < 768 }), `${address} at ${width}px`).toEqual([]);
        }
    }
    expect(screens).toBeGreaterThan(30);

    // Rows enough to pass under the bar that stays at the top.
    await page.setViewportSize({ width: 1280, height: 300 });
    await page.goto('/admin/members');
    await expect(page.getByRole('main').getByRole('checkbox').first()).toBeVisible();
    await goToTheEnd(page);
    expect.soft(await coveredStops(page, 40, 'Shift+Tab'), 'going back').toEqual([]);
    expect.soft(await coveredStops(page, 40), 'going on').toEqual([]);
});
