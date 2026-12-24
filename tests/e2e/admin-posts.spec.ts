import { expect, test } from './fixtures';

test('an administrator goes from the old address to a private diary and deletes it', async ({ newAdministrator, newMember }) => {
    const { page: writer } = await newMember('Paula');
    await writer.goto('/diary/new');
    await writer.getByRole('textbox', { name: 'Title' }).fill('Kept to myself');
    await writer.locator('[contenteditable=true]').fill('Nobody else reads this.');
    await writer.getByLabel('Visibility').selectOption('Owner only');
    await writer.getByRole('button', { name: 'Post', exact: true }).click();
    await expect(writer.getByRole('heading', { name: 'Kept to myself' })).toBeVisible();

    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/diaries');
    await expect(page).toHaveURL(/\/admin\/posts\?kind=diaries$/);
    await page.getByRole('searchbox').fill('Kept');
    await page.getByRole('searchbox').press('Enter');
    await expect(page).toHaveURL(/q=Kept/);
    await page.getByRole('button', { name: 'Delete Kept to myself' }).filter({ visible: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    await expect(page.getByText('Nothing found.')).toBeVisible();
});
