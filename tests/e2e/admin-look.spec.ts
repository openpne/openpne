import { expect, test } from './fixtures';

test('the preview follows what is written, leads to its setting when pressed, and a save reaches a member', async ({ newAdministrator, newMember }) => {
    const { page } = await newAdministrator('Iris');
    // From another React screen, which takes the sidebar away with it.
    await page.goto('/admin/members');
    await page.getByRole('link', { name: 'Site look settings' }).click();
    const preview = page.frameLocator('iframe');
    await expect(preview.locator('[data-look="logo"]').first()).toBeAttached();
    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/members$/);
    await page.goForward();
    await expect(preview.locator('[data-look="logo"]').first()).toBeAttached();

    await page.getByRole('button', { name: '#16a34a' }).click();
    await expect(preview.locator('html')).toHaveCSS('--primary', '#16a34a');
    // Not saved: another test's page may be drawing the site icon in the stored color.
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(preview.locator('html')).not.toHaveCSS('--primary', '#16a34a');

    await page.getByRole('button', { name: 'Home', exact: true }).click();
    const notice = page.getByLabel('Home notice');
    await notice.fill('Closed on **Friday**');
    await expect(preview.locator('[data-look="notice"] strong')).toHaveText('Friday');

    // Nothing pressed in the preview works, except that it leads to its setting.
    await page.getByRole('button', { name: 'Login screen', exact: true }).click();
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    await preview.locator('[data-look="notice"]').click();
    await expect(notice).toBeFocused();
    await preview.getByRole('link', { name: 'Groups' }).first().click();
    await expect(preview.locator('[data-look="notice"]')).toBeVisible();

    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(notice).toHaveValue('');
    await page.getByRole('button', { name: 'Redo' }).click();
    await page.keyboard.press('Control+s');
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();

    const { page: home } = await newMember('Noa');
    await home.goto('/');
    await expect(home.getByText('Closed on Friday')).toBeVisible();

    // The other tests of this site find the settings as they were.
    await notice.fill('');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
});

test('the blocks of the home are moved with the keyboard and left out', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Uma');
    await page.goto('/admin/look');
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    const names = page.locator('form li > div > button:nth-of-type(2)');
    await expect(names.first()).toContainText('Your upcoming events');

    const handle = page.getByRole('button', { name: 'Move Busy talks' });
    await handle.focus();
    for (let step = 0; step < 3; step++) {
        await page.keyboard.press('ArrowUp');
        await expect(handle).toBeFocused();
    }
    await expect(names.first()).toContainText('Busy talks');
    await page.getByRole('button', { name: 'Show Birthdays today' }).click();

    const saved = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/admin/look'));
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await saved;
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
    await page.reload();
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    await expect(names.first()).toContainText('Busy talks');
    await expect(page.getByRole('button', { name: 'Show Birthdays today' })).toHaveAttribute('aria-pressed', 'false');

    // The other tests of this site find the home as it was.
    await page.getByRole('button', { name: 'Show Birthdays today' }).click();
    await handle.focus();
    for (let step = 0; step < 3; step++) {
        await page.keyboard.press('ArrowDown');
    }
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
});
