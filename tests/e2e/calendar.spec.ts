import { expect, newGroup, test } from './fixtures';

test('a line put in the calendar is seen and changed by another member', async ({ newMember }) => {
    const { page, ...uma } = await newMember('Uma');
    const { page: theirs, ...ken } = await newMember('Ken');
    const group = newGroup('Matinee club', uma, ken);

    await page.goto(`/groups/${group}`);
    await page.getByRole('link', { name: 'Calendar' }).filter({ visible: true }).last().click();
    await page.getByRole('textbox', { name: /What is planned/ }).fill('19:00〜21:00 An old comedy');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await expect(page.getByRole('status').getByText(/Added "An old comedy"/)).toBeVisible();
    await expect(page.getByRole('textbox', { name: /What is planned/ })).toHaveValue('');

    // The calendar of every group they are in.
    await theirs.goto('/calendar');
    await theirs.getByRole('listitem').getByRole('button', { name: /An old comedy/ }).click();
    const dialog = theirs.getByRole('dialog');
    await expect(dialog.getByText('Added by Uma')).toBeVisible();
    await dialog.getByRole('button', { name: 'Edit' }).click();
    await dialog.getByLabel('Place').fill('The small hall');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(dialog).toBeHidden();
    await expect(theirs.getByRole('listitem').getByText('The small hall')).toBeVisible();

    await page.reload();
    await page.getByRole('listitem').getByRole('button', { name: /An old comedy/ }).click();
    await expect(page.getByText('Last changed by Ken')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();
    await page.getByRole('alertdialog').or(page.getByRole('dialog', { name: 'Delete this entry?' })).getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByRole('listitem').getByText('An old comedy')).toBeHidden();
});
