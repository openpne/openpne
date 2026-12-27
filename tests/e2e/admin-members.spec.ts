import { expect, test } from './fixtures';

test('an operation far down the list keeps the place, and says what came of it in view', async ({ newAdministrator, newMember }) => {
    const { page } = await newAdministrator('Mona');
    for (const name of ['Rob', 'Sue', 'Tim', 'Una', 'Vic', 'Wes']) {
        await newMember(name);
    }
    await page.setViewportSize({ width: 390, height: 500 });
    await page.goto('/admin/members');
    const menu = page.getByRole('button', { name: 'Operations on Rob' }).filter({ visible: true }).first();
    await menu.scrollIntoViewIfNeeded();
    await menu.click();
    await page.getByRole('menuitem', { name: 'Reject login' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Reject login' }).click();
    await expect(page.getByText('The member can no longer log in')).toBeInViewport();
    await expect(menu).toBeInViewport();
    await page.getByRole('main').getByRole('button', { name: 'Close' }).click();
    await expect(page.getByText('The member can no longer log in')).toHaveCount(0);
});

test('an administrator finds a member, rejects their login and lets them back, and exports the chosen ones', async ({
    newAdministrator,
    newMember,
}) => {
    const { page } = await newAdministrator('Mona');
    await newMember('Quentin');

    await page.goto('/admin/members');
    await page.getByRole('searchbox').fill('Quentin');
    await page.getByRole('searchbox').press('Enter');
    await expect(page).toHaveURL(/q=Quentin/);

    const operate = async (operation: string) => {
        await page.getByRole('button', { name: 'Operations on Quentin' }).click();
        await page.getByRole('menuitem', { name: operation }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: operation }).click();
    };
    await operate('Reject login');
    await expect(page.getByText('The member can no longer log in')).toBeVisible();
    await expect(page).toHaveURL(/q=Quentin/);
    await operate('Allow login');
    await expect(page.getByText('The member can log in again')).toBeVisible();

    // What is chosen goes with the list, not with the search that comes after it.
    await page.getByRole('checkbox', { name: 'Select Quentin' }).filter({ visible: true }).check();
    await page.getByRole('button', { name: 'Export selected members as CSV' }).click();
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download CSV' }).click();
    expect((await download).suggestedFilename()).toMatch(/^members-.*\.csv$/);
    await page.getByRole('searchbox').fill('');
    await page.getByRole('searchbox').press('Enter');
    await expect(page.getByRole('button', { name: 'Export selected members as CSV' })).toHaveCount(0);
    await page.getByRole('searchbox').fill('Quentin');
    await page.getByRole('searchbox').press('Enter');
    await expect(page).toHaveURL(/q=Quentin/);
    await expect(page.getByRole('checkbox', { name: 'Select Quentin' }).filter({ visible: true })).not.toBeChecked();
});

test('on a phone the filters are folded away, and one in use still shows and can be cleared', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Mona');
    await page.setViewportSize({ width: 390, height: 700 });
    await page.goto('/admin/members');
    const fold = page.getByRole('button', { name: 'Filter and order' });
    const state = page.getByRole('combobox', { name: 'Login rejected' });
    await expect(state).toBeHidden();
    await fold.click();
    await state.selectOption({ index: 1 });
    await expect(page).toHaveURL(/\?.*=/);
    // More than one can be set in a row.
    await expect(state).toBeFocused();
    await fold.click();
    await expect(state).toBeHidden();

    await page.reload();
    await page.getByRole('button', { name: /^Clear Login rejected: / }).click();
    await expect(page).toHaveURL(/\/admin\/members$/);
    await expect(page.getByRole('button', { name: /^Clear / })).toHaveCount(0);
    await expect(fold).toBeFocused();
});
