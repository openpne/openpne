import { expect, test } from './fixtures';

test('a group is made, joined and used for a topic, and its talk arrives without a reload', async ({ newMember }) => {
    const gil = await newMember('Gil');
    const hana = await newMember('Hana');

    await gil.page.goto('/groups/edit');
    await gil.page.getByLabel('Name').fill('Night sky watchers');
    await gil.page.getByRole('button', { name: 'Create' }).click();
    await expect(gil.page.getByRole('heading', { name: 'Night sky watchers' })).toBeVisible();
    const group = new URL(gil.page.url()).pathname;

    await hana.page.goto(group);
    await hana.page.getByRole('button', { name: 'Join' }).click();
    await expect(hana.page.getByRole('button', { name: 'Leave this group' })).toBeVisible();

    await hana.page.getByRole('link', { name: 'Create a topic' }).click();
    await hana.page.getByLabel('Title').fill('Where to meet');
    await hana.page.getByRole('textbox', { name: 'Body' }).pressSequentially('The hill, at nine.');
    await hana.page.getByRole('button', { name: 'Post' }).click();
    await expect(hana.page.getByRole('heading', { name: 'Where to meet' })).toBeVisible();
    await expect(hana.page.getByText('The hill, at nine.')).toBeVisible();

    await gil.page.goto(`${group}/talk`);
    await expect(gil.page.getByLabel('Message')).toBeVisible();
    await expect(gil.page).toHaveTitle(/Talk - Night sky watchers - /);
    await hana.page.goto(`${group}/talk`);
    await hana.page.getByLabel('Message').fill('Clear skies tonight');
    await hana.page.getByRole('button', { name: 'Send' }).click();
    await expect(hana.page.getByRole('listitem').filter({ hasText: 'Clear skies tonight' })).toBeVisible();
    await expect(gil.page.getByRole('listitem').filter({ hasText: 'Clear skies tonight' })).toBeVisible({ timeout: 30_000 });
});
