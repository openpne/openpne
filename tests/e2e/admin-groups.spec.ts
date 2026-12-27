import { expect, newGroup, test } from './fixtures';

test('an administrator corrects a group, makes everyone join it and deletes it', async ({ newAdministrator, newMember }) => {
    const { page: member } = await newMember('Paula');
    await member.goto('/groups/edit');
    await member.getByLabel('Name', { exact: true }).fill('Hikerz');
    await member.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(member.getByRole('heading', { name: 'Hikerz' })).toBeVisible();

    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/groups?q=Hiker');
    await page.getByRole('link', { name: 'Hikerz' }).filter({ visible: true }).click();
    await page.getByRole('textbox', { name: 'Name' }).fill('Hikers');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Saved')).toBeVisible();
    await expect(page.getByRole('searchbox')).toHaveValue('Hiker');

    const menu = page.getByRole('button', { name: 'Operations on Hikers' }).filter({ visible: true });
    await menu.click();
    await page.getByRole('menuitem', { name: 'Add all members' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Add all members' }).click();
    await expect(page.getByText(/members? added\./)).toBeVisible();

    await menu.click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByText('Deleted.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Hikers' })).toHaveCount(0);
});

test('a short word of a name is not broken in the list, beside a long one', async ({ newAdministrator, newMember }) => {
    const hana = await newMember('佐藤さくら子');
    newGroup('川沿いの道をゆっくり歩いて季節の花と鳥を見つける朝の散歩の会', hana);
    newGroup('ベランダ菜園', hana);

    const { page } = await newAdministrator('Oscar');
    await page.goto('/admin/groups');
    for (const name of ['佐藤さくら子', 'ベランダ菜園']) {
        const shown = page.getByRole('table').getByText(name, { exact: true }).first();
        await expect(shown).toBeVisible();
        const lines = await shown.evaluate((element) => {
            const range = document.createRange();
            range.selectNodeContents(element);

            return new Set([...range.getClientRects()].map(({ top }) => Math.round(top))).size;
        });
        expect(lines, name).toBe(1);
    }
});
