import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';

const focused = (page: Page) => page.evaluate(() => document.activeElement?.getAttribute('aria-label') ?? document.activeElement?.textContent ?? '');

test('the options of a choice are written, pasted and deleted from the keyboard', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Olga');
    const labels = async (name: 'caption_ja' | 'caption_en') => page.locator(`[data-label="${name}"]`).evaluateAll((all) => all.map((one) => (one as HTMLInputElement).value));
    const paste = (text: string) =>
        page.evaluate((text) => {
            const clipboardData = new DataTransfer();
            clipboardData.setData('text/plain', text);
            document.activeElement!.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }));
        }, text);
    await page.goto('/admin/profiles/create');
    await page.getByText('Custom field', { exact: true }).click();
    await page.getByLabel('Caption (Japanese)').fill('Region');
    await page.getByLabel('Caption (English)').fill('Region');
    await page.getByLabel('Field Name (ASCII)').fill('region_by_keyboard');
    await page.getByLabel('Form Type').selectOption('select');
    await page.getByRole('button', { name: 'Add an option' }).click();

    // Enter goes down, adds an option at the end, and stops at an empty one instead of saving.
    await page.keyboard.type('Hokkaido');
    await page.keyboard.press('Enter');
    await expect.poll(() => labels('caption_ja')).toEqual(['Hokkaido', '']);
    await expect(page.locator('[data-label="caption_ja"]').nth(1)).toBeFocused();
    await page.keyboard.press('Enter');
    await paste('Tohoku\r\nKanto\r\n\r\nKyushu\r\n');
    await expect.poll(() => labels('caption_ja')).toEqual(['Hokkaido', 'Tohoku', 'Kanto', 'Kyushu']);
    await expect(page.locator('[data-label="caption_ja"]').nth(3)).toBeFocused();

    await page.locator('[data-label="caption_en"]').first().focus();
    await paste('North\nNortheast');
    await expect.poll(() => labels('caption_en')).toEqual(['North', 'Northeast', '', '']);

    // Members' answers hang on the option, so a written one is pushed down as it is; one Ctrl+Z takes it all back.
    await page.locator('[data-label="caption_ja"]').nth(1).press('Home');
    await paste('Aomori\nIwate\n');
    await expect.poll(() => labels('caption_ja')).toEqual(['Hokkaido', 'Aomori', 'Iwate', 'Tohoku', 'Kanto', 'Kyushu']);
    await page.keyboard.press('Control+z');
    await expect.poll(() => labels('caption_ja')).toEqual(['Hokkaido', 'Tohoku', 'Kanto', 'Kyushu']);

    // Deleting goes on to the option that took the place.
    await page.getByRole('button', { name: 'Delete Kanto' }).focus();
    await page.keyboard.press('Enter');
    await expect.poll(() => focused(page)).toBe('Delete Kyushu');
    await page.keyboard.press('Enter');
    await expect.poll(() => focused(page)).toBe('Delete Tohoku');

    await page.locator('[data-label="caption_ja"]').first().press('Control+Enter');
    await expect(page).toHaveURL(/\/admin\/profiles$/);
    await page.getByRole('main').getByRole('link', { name: 'Region', exact: true }).click();
    await expect.poll(() => labels('caption_ja')).toEqual(['Hokkaido', 'Tohoku']);
});
