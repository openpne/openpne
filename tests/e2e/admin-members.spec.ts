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
