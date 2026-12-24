import { expect, test } from './fixtures';

test('an administrator changes a setting, is asked before leaving it unsaved, and goes on to a Filament screen', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Rosa');

    await page.goto('/admin');
    await page.getByRole('link', { name: 'Link preview settings' }).click();
    await expect(page.getByRole('heading', { name: 'Link preview settings', level: 1 })).toBeVisible();
    const preview = page.getByRole('switch', { name: 'Fetch link previews' });
    const label = page.getByText('Fetch link previews');
    const before = await preview.isChecked();
    await label.click();

    const menu = page.getByRole('navigation', { name: 'Menu' });
    await menu.getByRole('link', { name: 'AI account settings' }).click();
    await page.getByRole('button', { name: 'Keep writing' }).click();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();

    await menu.getByRole('link', { name: 'AI account settings' }).click();
    await expect(page.getByRole('heading', { name: 'AI account settings', level: 1 })).toBeVisible();
    await menu.getByRole('link', { name: 'Sticker settings', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/sticker-settings$/);
    await page.goBack();
    await menu.getByRole('link', { name: 'Link preview settings' }).click();
    await expect(preview).toBeChecked({ checked: !before });

    // The other tests of this site find the setting as it was.
    await label.click();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
});
