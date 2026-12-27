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
    await dialog.getByRole('button', { name: 'Place' }).click();
    await dialog.getByLabel('Place', { exact: true }).fill('The small hall');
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

test('a day agreed on in talk is put in the calendar from the message, and the others see it', async ({ newMember }) => {
    const { page, ...nora } = await newMember('Nora');
    const { page: theirs, ...otto } = await newMember('Otto');
    const group = newGroup('Rowing crew', nora, otto);
    const year = new Date().getFullYear() + 1;

    await page.goto(`/groups/${group}/talk`);
    await page.getByRole('textbox', { name: 'Message' }).fill(`We row on ${year}/06/05 at 9:30`);
    await page.getByRole('button', { name: 'Send' }).click();

    await theirs.goto(`/groups/${group}/talk`);
    await page.getByRole('button', { name: /^Add .* 0?9:30 to the calendar$/ }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('What is planned').fill('First outing');
    await dialog.getByRole('button', { name: 'Add', exact: true }).click();
    await expect(page.getByRole('link', { name: 'In the calendar: First outing' })).toBeVisible();

    // Nobody reloads the other member's screen, which asks every 8 seconds.
    await expect(theirs.getByRole('link', { name: 'In the calendar: First outing' })).toBeVisible({ timeout: 15_000 });
    await theirs.getByRole('link', { name: 'In the calendar: First outing' }).click();
    await expect(theirs.getByRole('listitem').getByRole('button', { name: /First outing/ })).toBeVisible();
});

test('an entry comes back every week, and one of its days is taken out and another moved', async ({ newMember }) => {
    const { page, ...ada } = await newMember('Ada');
    const group = newGroup('Bell ringers', ada);

    await page.goto(`/groups/${group}/calendar?day=2027-06-02`);
    await page.getByRole('button', { name: 'Add a place, a note, more days, repeats or a color' }).click();
    const form = page.getByRole('dialog');
    await form.getByLabel('What is planned').fill('Ringing');
    await form.getByRole('button', { name: 'Repeats' }).click();
    await form.getByLabel('Repeats', { exact: true }).selectOption({ label: 'Every week on Wednesday' });
    await form.getByRole('button', { name: 'Add', exact: true }).click();
    await expect(page.locator('[data-day="2027-06-30"]')).toHaveAccessibleName(/Ringing/);

    await page.locator('[data-day="2027-06-09"]').click();
    await page.getByRole('listitem').getByRole('button', { name: /Ringing/ }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Skip this day' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Skip this day' }).click();
    await expect(page.locator('[data-day="2027-06-09"]')).toHaveAccessibleName(/Nothing planned/);
    await expect(page.locator('[data-day="2027-06-16"]')).toHaveAccessibleName(/Ringing/);

    const move = async (day: string, to: string, button = 'Change every day') => {
        await page.locator(`[data-day="${day}"]`).click();
        await page.getByRole('listitem').getByRole('button', { name: /Ringing/ }).click();
        await page.getByRole('dialog').getByRole('button', { name: button }).click();
        await page.getByRole('dialog').getByLabel('First day').fill(to);
        await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    };
    await move('2027-06-16', '2027-06-17', 'Change this day');
    await expect(page.locator('[data-day="2027-06-17"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-day="2027-06-17"]')).toHaveAccessibleName(/Ringing/);
    await expect(page.locator('[data-day="2027-06-16"]')).toHaveAccessibleName(/Nothing planned/);
    await expect(page.locator('[data-day="2027-06-23"]')).toHaveAccessibleName(/Ringing/);

    // Moved to Thursdays from a month it reaches, it is followed there and not to its first day.
    await page.goto(`/groups/${group}/calendar?month=2027-08`);
    await move('2027-08-04', '2027-06-03');
    await expect(page.locator('[data-day="2027-08-05"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-day="2027-08-05"]')).toHaveAccessibleName(/Ringing/);
    // Out of the weeks shown, it is followed to its month.
    await move('2027-08-05', '2027-10-07');
    await expect(page.locator('[data-day="2027-10-07"]')).toHaveAttribute('aria-pressed', 'true');
});

test("a member's own entry stands beside the group's and the others do not see it", async ({ newMember }) => {
    const { page, ...iris } = await newMember('Iris');
    const { page: theirs, ...paul } = await newMember('Paul');
    newGroup('Garden club', iris, paul);

    await page.goto('/calendar?day=2027-06-02');
    const line = page.getByRole('textbox', { name: /What is planned/ });
    const add = page.getByRole('button', { name: 'Add', exact: true });
    await line.fill('10:00 Dentist');
    await add.click();
    // Nothing is taken for granted: where it goes is asked for.
    await expect(page.getByRole('alert')).toHaveText('Choose the calendar to add it to.');
    await page.getByLabel('Add it to').selectOption('An entry only you see');
    await add.click();
    await expect(page.getByRole('status').getByText(/Added "Dentist"/)).toBeVisible();
    await page.getByLabel('Add it to').selectOption('Garden club');
    await line.fill('15:00 Weeding');
    await add.click();
    await expect(page.getByRole('status').getByText(/Added "Weeding"/)).toBeVisible();

    await page.getByRole('listitem').getByRole('button', { name: /Dentist/ }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Only you see this entry.')).toBeVisible();
    await dialog.getByRole('button', { name: 'Edit' }).click();
    await dialog.getByLabel('What is planned').fill('Dentist and shopping');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('listitem').getByText('Dentist and shopping')).toBeVisible();

    await theirs.goto('/calendar?day=2027-06-02');
    await expect(theirs.getByRole('listitem').getByText('Weeding')).toBeVisible();
    await expect(theirs.getByText('Dentist')).toHaveCount(0);
});

test('a month of another year is picked from the name of the month', async ({ newMember }) => {
    const { page, ...vera } = await newMember('Vera');
    const group = newGroup('Orchard club', vera);
    const year = new Date().getFullYear() + 1;

    await page.goto(`/groups/${group}`);
    await page.goto(`/groups/${group}/calendar`);
    const line = page.getByRole('textbox', { name: /What is planned/ });
    await line.fill('Pick the apples');
    await page.getByRole('button', { name: /Jump to a month/ }).click();
    await page.getByRole('link', { name: `May ${year}` }).click();
    await expect(page.locator(`[data-day="${year}-05-15"]`)).toBeVisible();
    await expect(page.getByRole('link', { name: `May ${year}` })).toBeHidden();
    await expect(page.getByRole('button', { name: `May ${year} Jump to a month` })).toBeFocused();
    await expect(line).toHaveValue('Pick the apples');
    await line.fill('');
    // As with the steps beside it, Back leaves the calendar.
    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`/groups/${group}$`));
});
