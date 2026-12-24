import { expect, test } from './fixtures';

test('the focus stays on the control that changed the list', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/members');

    const order = page.getByRole('columnheader', { name: 'ID' }).getByRole('button');
    await order.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/sort=/);
    await expect(order).toBeFocused();

    const search = page.getByRole('searchbox');
    await search.fill('Oscar');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/q=Oscar/);
    await expect(search).toBeFocused();

    const status = page.getByRole('combobox').first();
    await status.focus();
    await page.keyboard.press('ArrowDown');
    await expect(page).toHaveURL(/administrator=1/);
    await expect(status).toBeFocused();
});
