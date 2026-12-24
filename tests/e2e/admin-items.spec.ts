import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';

const names = (page: Page) => page.getByRole('main').getByRole('listitem').getByRole('link').allTextContents();

test('an administrator adds navigation items, puts them in order and deletes one', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Nadia');
    await page.goto('/admin/navigations');
    const before = await names(page);

    for (const name of ['First', 'Second', 'Third']) {
        await page.getByRole('link', { name: 'Add Navigation item' }).click();
        await page.getByLabel('Type').selectOption({ label: 'Global navigation (guests)' });
        await page.getByLabel('Link URL').fill('/member/search');
        await page.getByLabel('Caption (Japanese)').fill(name);
        await page.getByLabel('Caption (Japanese)').press('Control+s');
        await expect(page.getByRole('main').getByRole('link', { name, exact: true })).toBeVisible();
    }
    const added = async () => (await names(page)).filter((name) => !before.includes(name));

    const saved = () => page.waitForResponse((response) => response.url().endsWith('/order'));
    const handle = page.getByRole('button', { name: 'Move Third' });
    await handle.scrollIntoViewIfNeeded();
    const from = (await handle.boundingBox())!;
    const to = (await page.getByRole('button', { name: 'Move First' }).boundingBox())!;
    let order = saved();
    await page.mouse.move(from.x + 20, from.y + 20);
    await page.mouse.down();
    await page.mouse.move(from.x + 20, to.y + 5, { steps: 8 });
    await page.mouse.up();
    await order;
    expect(await added()).toEqual(['Third', 'First', 'Second']);

    order = saved();
    await page.getByRole('button', { name: 'Move First' }).press('ArrowUp');
    await order;
    await expect(page.getByRole('button', { name: 'Move First' })).toBeFocused();
    await page.reload();
    await expect(page.getByRole('link', { name: 'First', exact: true })).toBeVisible();
    expect(await added()).toEqual(['First', 'Third', 'Second']);

    await page.getByRole('button', { name: 'Operations on Third' }).click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    expect(await added()).toEqual(['First', 'Second']);
});
