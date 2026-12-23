import { expect, test } from './fixtures';

test('a member moves to Classic, writes a diary entry there and posts to the timeline from the home', async ({ newMember }) => {
    const { page } = await newMember('Kim');

    await page.goto('/member/config');
    await page.getByRole('radio', { name: /^Classic/ }).check();
    await page.getByRole('button', { name: 'Switch' }).click();
    await expect(page.getByRole('button', { name: 'Logout' })).toBeVisible();

    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Written on Classic');
    await page.getByLabel('Body').fill('The old look, still here.');
    await page.locator('form').filter({ has: page.getByLabel('Body') }).locator('[type=submit]').click();
    // On another page: a form that was refused shows the same words again.
    await page.goto('/diary/listMember');
    await page.getByRole('link', { name: 'Written on Classic' }).first().click();
    await expect(page.getByText('The old look, still here.')).toBeVisible();

    await page.goto('/');
    await page.getByPlaceholder('What are you doing?').fill('Hello from the home');
    await page.locator('form').filter({ has: page.getByPlaceholder('What are you doing?') }).locator('[type=submit]').click();
    await page.goto('/timeline');
    await expect(page.getByText('Hello from the home').filter({ visible: true })).toBeVisible();
});
