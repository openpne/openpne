import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';

const toSettings = (page: Page) => page.getByRole('navigation', { name: 'Menu' }).getByRole('link', { name: 'Settings', exact: true }).click();
const openSettings = async (page: Page, name: string) => {
    await toSettings(page);
    await page.getByRole('main').getByRole('link', { name, exact: true }).click();
};

test('an administrator changes a setting, is asked before leaving it unsaved, and comes back from the look editor', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Rosa');

    await page.goto('/admin');
    await openSettings(page, 'Link preview settings');
    await expect(page.getByRole('heading', { name: 'Link preview settings', level: 1 })).toBeVisible();
    // Not the previews themselves, which link-card.spec.ts needs on at any moment.
    const preview = page.getByRole('switch', { name: 'Play YouTube videos on the page' });
    const label = page.getByText('Play YouTube videos on the page');
    const before = await preview.isChecked();
    await label.click();

    await toSettings(page);
    await page.getByRole('button', { name: 'Keep writing' }).click();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();

    await openSettings(page, 'AI account settings');
    await expect(page.getByRole('heading', { name: 'AI account settings', level: 1 })).toBeVisible();
    // The link over the title leads back to the list.
    await page.getByRole('main').getByRole('link', { name: 'Settings', exact: true }).click();
    await page.getByRole('link', { name: 'Site look settings' }).click();
    await expect(page).toHaveURL(/\/admin\/look$/);
    await page.getByRole('link', { name: 'Back to the admin panel' }).click();
    await page.getByRole('link', { name: 'Link preview settings' }).click();
    await expect(preview).toBeChecked({ checked: !before });

    // The other tests of this site find the setting as it was.
    await label.click();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
});

test('a settings screen reached with Back shows what is stored, and a save there leaves the rest alone', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Vera');
    const open = async (name: string) => {
        await openSettings(page, name);
        await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible();
    };
    const age = page.getByRole('switch', { name: /their age public/ });
    const label = page.locator('main label', { hasText: 'their age public' });

    await page.goto('/admin/member-privacy-settings');
    await expect(age).not.toBeChecked();
    await open('AI account settings');
    await open('Member privacy settings');
    await label.click();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
    // Until the visit has finished the form still counts as unsaved, and Back would be asked about.
    await expect(page.getByRole('button', { name: 'Save' })).toBeEnabled();

    // Past the list of the settings each time.
    await page.goBack();
    await page.goBack();
    await expect(page.getByRole('heading', { name: 'AI account settings', level: 1 })).toBeVisible();
    await page.goBack();
    await page.goBack();
    await expect(page.getByRole('heading', { name: 'Member privacy settings', level: 1 })).toBeVisible();
    await expect(age).toBeChecked();

    // Ctrl+S saves, and Enter on a switch presses it.
    await age.focus();
    await page.keyboard.press('Enter');
    await expect(age).not.toBeChecked();
    const saved = page.waitForResponse((response) => response.request().method() === 'PUT');
    await page.keyboard.press('Control+s');
    expect((await saved).request().postDataJSON()).toEqual({ allow_web_public_age: false });
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
});

test('a text setting is stored as it was typed', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Mona');

    await page.goto('/admin/site-policy-settings');
    const message = page.getByLabel('Terms of service');
    await message.fill('  # Hello\n\n');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
    await page.reload();
    await expect(message).toHaveValue('  # Hello\n\n');

    // The other tests of this site find the setting as it was.
    await message.fill('');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();
});

test('the panel is made dark for this browser, and stays so on the next screen', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Dora');
    const dark = page.locator('html.dark');

    await page.goto('/admin/diary-settings');
    await expect(dark).toHaveCount(0);
    await page.getByRole('button', { name: 'Appearance' }).click();
    await page.getByRole('menuitemradio', { name: 'Dark' }).click();
    await expect(dark).toHaveCount(1);
    await page.goto('/admin/members');
    await expect(dark).toHaveCount(1);
    await page.getByRole('button', { name: 'Appearance' }).click();
    await expect(page.getByRole('menuitemradio', { name: 'Dark' })).toBeChecked();
});

test('the box over the menu leads to a setting by its name, and to the list that searches what members made', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Ines');

    await page.goto('/admin');
    const box = page.getByRole('textbox', { name: 'Find a setting or a screen' });
    await box.fill('access block');
    await page.getByRole('link', { name: 'Access block Feature settings' }).click();
    await expect(page.getByRole('heading', { name: 'Feature settings', level: 1 })).toBeVisible();
    await expect(page.locator('#feature_block_enabled')).toBeFocused();
    await expect(page.getByRole('switch', { name: 'Access block' })).toBeInViewport();
    await expect(page.getByRole('navigation', { name: 'Menu' }).getByRole('link', { name: 'Settings', exact: true })).toHaveAttribute('aria-current', 'true');

    // On the page it is already on there is no visit, so nothing unsaved is asked about.
    await page.locator('#feature_polls_enabled label').first().click();
    await box.fill('access block');
    await page.getByRole('link', { name: 'Access block Feature settings' }).click();
    await expect(page.locator('#feature_block_enabled')).toBeFocused();
    await page.locator('#feature_polls_enabled label').first().click();

    // Enter opens the first, here before the answer with the lists may have come.
    await box.fill('Ines');
    await box.press('Enter');
    await expect(page).toHaveURL(/\/admin\/members\?q=Ines$/);
});
