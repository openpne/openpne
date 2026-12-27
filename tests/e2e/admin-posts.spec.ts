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
    // Its author's alone: it can be deleted, not read.
    await expect(page.getByRole('button', { name: 'Kept to myself', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Delete Kept to myself' }).filter({ visible: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    await expect(page.getByText('Nothing found.')).toBeVisible();
});

test('an administrator reads a post and deletes it from there', async ({ newAdministrator, newMember }) => {
    const { page: writer } = await newMember('Paula');
    await writer.goto('/diary/new');
    await writer.getByRole('textbox', { name: 'Title' }).fill('Buy this');
    await writer.locator('[contenteditable=true]').fill('A long story that ends in an advertisement.');
    await writer.getByRole('button', { name: 'Post', exact: true }).click();
    await expect(writer.getByRole('heading', { name: 'Buy this' })).toBeVisible();

    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/posts?q=Buy');
    const open = page.getByRole('button', { name: 'Buy this', exact: true }).filter({ visible: true });
    await open.click();
    const post = page.getByRole('dialog', { name: 'Buy this' });
    await expect(post.getByText('ends in an advertisement.')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(open).toBeFocused();

    await open.click();
    await post.getByRole('button', { name: 'Delete' }).click();
    const question = page.getByRole('alertdialog');
    await question.getByRole('button', { name: 'Cancel' }).click();
    await expect(open).toBeFocused();
    await open.click();
    await post.getByRole('button', { name: 'Delete' }).click();
    await question.getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    await expect(page.getByText('Nothing found.')).toBeVisible();
});
