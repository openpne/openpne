import { expect, seed, test } from './fixtures';

test('Back from an entry returns to the place in a list that was read on', async ({ newMember }) => {
    const { page, id } = await newMember('Hana');
    const writer = await newMember('Ken');
    seed('friends-diaries', String(id), String(writer.id), '25');
    await page.goto('/diary/listFriend');
    const entries = page.getByRole('main').getByRole('link', { name: 'A day out' });
    await expect(entries).toHaveCount(20);
    await page.getByRole('button', { name: 'Load more' }).click();
    await expect.poll(() => entries.count()).toBe(25);

    await entries.nth(23).scrollIntoViewIfNeeded();
    const place = await page.evaluate(() => window.scrollY);
    const address = String(await entries.nth(23).getAttribute('href'));
    await entries.nth(23).click();
    await expect(page).toHaveURL(new RegExp(`${address}$`));
    const read = page.waitForResponse((answer) => answer.url().endsWith('/diary/listFriend'));
    await page.goBack();
    await read;

    await expect(entries.nth(23)).toBeInViewport();
    expect(Math.abs((await page.evaluate(() => window.scrollY)) - place)).toBeLessThan(50);
});

test('Back after an entry is posted, or deleted, does not lead to the empty form or the deleted entry', async ({ newMember }) => {
    const { page } = await newMember('Jun');
    await page.goto('/diary/list');
    await page.getByRole('link', { name: 'Write a diary' }).first().click();
    await page.getByLabel('Title').fill('Only once');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Written.');
    await page.getByRole('button', { name: 'Post' }).click();
    await expect(page).toHaveURL(/\/diary\/\d+$/);
    await page.goBack();
    await expect(page).toHaveURL(/\/diary\/list$/);

    await page.getByRole('main').getByRole('link', { name: 'Only once' }).click();
    await page.getByRole('main').getByRole('button', { name: 'More actions' }).click();
    await page.getByText('Delete', { exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page).toHaveURL(/\/diary\/listMember$/);
    await page.goBack();
    await expect(page).toHaveURL(/\/diary\/list$/);
    await expect(page.getByRole('alertdialog')).toBeHidden();
});
