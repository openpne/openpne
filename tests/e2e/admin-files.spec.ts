import { expect, test } from './fixtures';

const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

test('an administrator uploads a public picture, finds it in the history and deletes it', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/files');
    await page.getByRole('button', { name: 'Upload image' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Image').setInputFiles({ name: 'words.png', mimeType: 'image/png', buffer: Buffer.from('no picture') });
    await dialog.getByRole('button', { name: 'Upload' }).click();
    await expect(dialog.getByRole('alert')).toBeVisible();
    await dialog.getByLabel('Image').setInputFiles({ name: 'dot.png', mimeType: 'image/png', buffer: PIXEL });
    await dialog.getByRole('button', { name: 'Upload' }).click();
    await expect(page.getByText(/Image uploaded.*Public URL: http/)).toBeVisible();

    await page.goto('/admin/operations');
    await expect(page.getByText('Uploaded a public image').filter({ visible: true })).toBeVisible();

    await page.goto('/admin/files?q=dot.png');
    await page.getByRole('checkbox', { name: 'Select dot.png' }).filter({ visible: true }).check();
    await page.getByRole('button', { name: 'Delete the selected files' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    await expect(page.getByText('Nothing found.')).toBeVisible();
});
