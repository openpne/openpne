import { randomUUID } from 'node:crypto';
import { expect, signIn, test } from './fixtures';
import { php } from './site/env';

test('the first administrator registers from the printed link, writes the terms and signs in again', async ({ newVisitor }) => {
    const email = `${randomUUID()}@example.com`;
    const password = 'plenty-of-pelicans-9';
    const page = await newVisitor();

    await page.goto(php('artisan', 'openpne:admin:invite', email).trim());
    await page.getByLabel('Nickname').fill('Dana');
    await page.getByLabel('Password *', { exact: true }).fill(password);
    await page.getByLabel('Confirm password').fill(password);
    await page.getByRole('button', { name: 'Create an account' }).click();
    await expect(page).toHaveURL(/\/admin$/);

    await page.getByRole('link', { name: 'Settings', exact: true }).click();
    await page.getByRole('link', { name: 'Site policy settings' }).click();
    await page.getByLabel('Terms of service').fill('Be **kind** to one another.');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved', { exact: true })).toBeVisible();

    const visitor = await newVisitor();
    await visitor.goto('/terms');
    await expect(visitor.getByText('kind', { exact: true })).toHaveCSS('font-weight', /^[67]00$/);

    await signIn(visitor, { email, password });
    await expect(visitor.getByRole('button', { name: 'Account menu' })).toContainText('Dana');
});
