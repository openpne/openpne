import type { Locator, Route } from '@playwright/test';
import { expect, newGroup, test } from './fixtures';

test('a list is made, one member takes something on, and another ticks it', async ({ newMember }) => {
    const { page, ...ivy } = await newMember('Ivy');
    const { page: theirs, ...jun } = await newMember('Jun');
    const group = newGroup('Lantern makers', ivy, jun);

    await page.goto(`/groups/${group}/todo`);
    await page.getByRole('button', { name: 'Add a list' }).click();
    await page.getByLabel('Name of the list').fill('Summer festival');
    await page.getByRole('dialog').getByRole('button', { name: 'Add' }).click();
    const line = page.getByRole('textbox', { name: 'Add to Summer festival' });
    await line.fill('by 1/9 Book the hall');
    await expect(page.getByText(/^By .*9/)).toBeVisible();
    await line.press('Enter');
    await expect(page.getByRole('button', { name: 'Book the hall', exact: true })).toBeVisible();
    await expect(line).toHaveValue('');
    await expect(line).toBeFocused();

    // On the group's page, where a member comes by.
    await theirs.goto(`/groups/${group}`);
    await theirs.getByRole('button', { name: 'I will do it: Book the hall' }).click();
    await expect(theirs.getByRole('button', { name: 'I will do it: Book the hall' })).toBeHidden();
    await theirs.goto('/todo');
    const tick = theirs.getByRole('checkbox', { name: 'Done: Book the hall' });
    // Shown before it is saved.
    const saved = theirs.waitForResponse((response) => response.url().endsWith('/done'));
    // Twice in a row, as a shaking finger does: it is ticked once.
    await tick.dblclick();
    await expect(tick).toBeChecked();
    await saved;

    await page.reload();
    await expect(page.getByText('All done')).toBeVisible();
    await page.getByRole('button', { name: 'Done: 1' }).click();
    await expect(page.getByText('Done by Jun')).toBeVisible();
});

test('a tick of what has been deleted meanwhile says so and does not stand', async ({ newMember }) => {
    const { page } = await newMember('Kay');
    await page.goto('/todo');
    const line = page.getByRole('textbox', { name: 'Add to Your own' });
    await line.fill('Dentist');
    await line.press('Enter');
    const tick = page.getByRole('checkbox', { name: 'Done: Dentist' });
    await expect(tick).toBeVisible();

    const other = await page.context().newPage();
    await other.goto('/todo');
    await other.getByRole('button', { name: 'Dentist', exact: true }).click();
    await other.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();
    await other.getByRole('alertdialog').or(other.getByRole('dialog', { name: 'Delete this to-do?' })).getByRole('button', { name: 'Delete' }).click();
    await expect(other.getByRole('checkbox')).toHaveCount(0);

    await tick.click();
    await expect(page.getByText('This to-do has been deleted.')).toBeVisible();
    await expect(tick).toBeHidden();
});

test('the table another app exported is looked through and put on a new list', async ({ newMember }) => {
    const { page, ...nell } = await newMember('Nell');
    const group = newGroup('Garden', nell);
    await page.goto(`/groups/${group}/todo`);
    await page.getByRole('button', { name: 'Bring from another app' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('CSV or text file').setInputFiles({
        name: 'spring.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('Name,Section,Due Date,Completed At,Notes\nBuy seeds,Beds,2027-03-01,,"Beans, peas"\nDig,Beds,,2026-12-01,\nFix the gate,Path,every Monday,,\n'),
    });
    const preview = dialog.getByRole('list', { name: 'What will be added' });
    await expect(preview.getByRole('listitem')).toHaveCount(2);
    await expect(preview.getByText('every Monday')).toBeVisible();
    await dialog.getByLabel('Bring what is done too (1)').check();
    await expect(dialog.getByLabel('Name of the list')).toHaveValue('spring');
    await dialog.getByRole('button', { name: 'Add 3 to-dos' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('heading', { name: 'spring' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Fix the gate', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Done: 1' })).toBeVisible();
});

test('what another member changed while the form was open is not written back', async ({ newMember }) => {
    const { page, ...lea } = await newMember('Lea');
    const { page: theirs, ...max } = await newMember('Max');
    const group = newGroup('Choir', lea, max);
    await page.goto(`/groups/${group}/todo`);
    await page.getByRole('button', { name: 'Add a list' }).click();
    await page.getByLabel('Name of the list').fill('Concert');
    await page.getByRole('dialog').getByRole('button', { name: 'Add' }).click();
    await page.getByRole('textbox', { name: 'Add to Concert' }).fill('Print the notes');
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Print the notes', exact: true }).click();
    await page.getByRole('dialog').getByLabel('Note').fill('Forty of them');

    await theirs.goto(`/groups/${group}/todo`);
    await theirs.getByRole('button', { name: 'I will do it: Print the notes' }).click();
    await expect(theirs.getByRole('button', { name: 'I will do it: Print the notes' })).toBeHidden();
    await theirs.waitForLoadState('networkidle');

    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page.getByRole('listitem').filter({ hasText: 'Print the notes' })).toContainText('Max');
});

test('what is asked for in talk is made into a to-do, which leads back to it', async ({ newMember }) => {
    const { page, ...olga } = await newMember('Olga');
    const { page: theirs, ...pim } = await newMember('Pim');
    const group = newGroup('Brass band', olga, pim);
    await page.goto(`/groups/${group}/talk`);
    const soon = new Date(Date.now() + 9 * 864e5);
    await page.getByRole('textbox', { name: 'Message' }).fill(`Please book the hall by ${soon.getMonth() + 1}/${soon.getDate()}`);
    await page.getByRole('button', { name: 'Send' }).click();

    await theirs.goto(`/groups/${group}/talk`);
    await theirs.getByRole('button', { name: /^Add to the to-dos, by/ }).click();
    const form = theirs.getByRole('dialog');
    await expect(form.getByLabel('What to do')).toHaveValue('Please book the hall');
    await expect(form.getByLabel('List')).toHaveValue('');
    await form.getByLabel('Assigned to').selectOption('You');
    await form.getByRole('button', { name: 'Add' }).click();
    await expect(form).toBeHidden();
    // The other member's open screen asks every 8 seconds.
    await expect(page.getByRole('link', { name: 'To-do: Please book the hall' })).toBeVisible({ timeout: 15_000 });

    await theirs.getByRole('link', { name: 'To-do: Please book the hall' }).click();
    await theirs.getByRole('button', { name: 'Please book the hall', exact: true }).click();
    await theirs.getByRole('link', { name: 'What was said in the talk' }).click();
    await expect(theirs).toHaveURL(/\/talk\?m=\d+/);

    // Done, it is still found from there.
    await page.goto(`/groups/${group}/todo`);
    // Drawn before it is written, and leaving meanwhile would take the write back.
    const written = page.waitForResponse((response) => response.request().method() !== 'GET' && response.url().includes('/todo'));
    await page.getByRole('checkbox').click();
    await written;
    await expect(page.getByRole('checkbox')).toBeChecked();
    await page.goto(`/groups/${group}/talk`);
    await page.getByRole('link', { name: 'To-do, done: Please book the hall' }).click();
    await expect(page.getByRole('checkbox', { name: 'Done: Please book the hall' })).toBeChecked();
});

const LONG = 'Ask everyone what they can carry, who has a stove and who has a tent, '.repeat(2).trim();

test('a star puts a to-do first for everyone, and a slip is taken back', async ({ newMember }) => {
    const { page, ...rie } = await newMember('Rie');
    const { page: theirs, ...sam } = await newMember('Sam');
    const group = newGroup('Hikers', rie, sam);
    await page.goto(`/groups/${group}/todo`);
    await page.getByRole('button', { name: 'Add a list' }).click();
    await page.getByLabel('Name of the list').fill('Spring walk');
    await page.getByRole('dialog').getByRole('button', { name: 'Add' }).click();
    const line = page.getByRole('textbox', { name: 'Add to Spring walk' });
    for (const title of ['Buy a map', LONG, 'Book the hut']) {
        await line.fill(title);
        await line.press('Enter');
        await expect(page.getByRole('button', { name: title, exact: true })).toBeVisible();
    }
    const first = page.getByRole('checkbox').first();
    await expect(first).toHaveAccessibleName('Done: Buy a map');

    // Narrow, for the long one to make a tall row.
    await page.setViewportSize({ width: 480, height: 900 });
    const star = page.getByRole('button', { name: 'Star: Book the hut' });
    const saved = page.waitForResponse((response) => response.url().endsWith('/star'));
    const { x, y, width, height } = (await star.boundingBox())!;
    const [middle, centre] = [x + width / 2, y + height / 2];
    // As a hand does it, with time for the row to move away in between.
    await page.mouse.click(middle, centre);
    await expect(first).toHaveAccessibleName('Done: Book the hut');
    await expect(star).toBeFocused();
    await page.mouse.down({ clickCount: 2 });
    await page.mouse.up({ clickCount: 2 });
    await expect(star).toHaveAttribute('aria-pressed', 'true');
    await expect(first).toHaveAccessibleName('Done: Book the hut');
    // The second click lands on the tall row that has come in its place, beside its star.
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Star: Buy a map' })).toHaveAttribute('aria-pressed', 'false');
    await saved;

    await theirs.goto(`/groups/${group}`);
    await expect(theirs.getByRole('checkbox').first()).toHaveAccessibleName('Done: Book the hut');
    await theirs.getByRole('button', { name: 'Star: Book the hut' }).click();
    await expect(theirs.getByRole('checkbox').first()).toHaveAccessibleName('Done: Buy a map');
});

test('lines written faster than they are saved are each a to-do of their own', async ({ newMember }) => {
    const { page } = await newMember('Mia');
    await page.goto('/todo');
    const line = page.getByRole('textbox', { name: 'Add to Your own' });
    await page.route('**/todo', async (route) => {
        if (route.request().method() === 'POST') {
            await new Promise((resolve) => setTimeout(resolve, 400));
        }
        await route.continue();
    });
    await line.focus();
    for (const title of ['Milk', 'Eggs', 'Bread']) {
        await page.keyboard.type(title);
        await page.keyboard.press('Enter');
    }
    await expect(line).toHaveValue('');
    await expect(page.getByRole('checkbox')).toHaveCount(3);
    expect(await page.getByRole('checkbox').evaluateAll((boxes) => boxes.map((box) => box.getAttribute('aria-label')))).toEqual(['Done: Milk', 'Done: Eggs', 'Done: Bread']);

    // A refused one waits while the next is being written, and goes with it.
    const refuse = async (route: Route) => {
        await new Promise((resolve) => setTimeout(resolve, 400));
        await route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON(), title: '' }) });
    };
    await page.unrouteAll({ behavior: 'wait' });
    await page.route('**/todo', refuse, { times: 1 });
    await page.keyboard.type('Salt');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Tea');
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(line).toHaveValue('Tea');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('checkbox', { name: 'Done: Salt' })).toBeVisible();
    await expect(page.getByRole('checkbox', { name: 'Done: Tea' })).toBeVisible();

    // With nothing written after it, it comes back to the field.
    await page.route('**/todo', refuse, { times: 1 });
    await page.keyboard.type('Rice');
    await page.keyboard.press('Enter');
    await expect(line).toHaveValue('');
    await expect(line).toHaveValue('Rice');
    await expect(page.getByRole('checkbox')).toHaveCount(5);
});

test('lines written on two lists at once, and one that comes back with who does it, are each saved once', async ({ newMember }) => {
    const { page, ...nia } = await newMember('Nia');
    const oto = await newMember('Oto');
    const group = newGroup('Kite makers', nia, oto);
    await page.goto(`/groups/${group}/todo`);
    for (const name of ['Food', 'Games']) {
        await page.getByRole('button', { name: 'Add a list' }).click();
        await page.getByLabel('Name of the list').fill(name);
        await page.getByRole('dialog').getByRole('button', { name: 'Add' }).click();
        await expect(page.getByRole('dialog')).toBeHidden();
    }
    const [food, games] = ['Food', 'Games'].map((name) => page.getByRole('textbox', { name: `Add to ${name}` })) as [Locator, Locator];
    await page.route(`**/groups/${group}/todo`, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 300));
        await route.continue();
    });
    for (const [line, titles] of [[food, ['Rice', 'Tea']], [games, ['Ball']]] as const) {
        for (const title of titles) {
            await line.fill(title);
            await line.press('Enter');
        }
    }
    for (const title of ['Rice', 'Tea', 'Ball']) {
        await expect(page.getByRole('checkbox', { name: `Done: ${title}` })).toHaveCount(1);
    }
    await expect(food).toHaveValue('');

    await page.unrouteAll({ behavior: 'wait' });
    await page.route(`**/groups/${group}/todo`, (route) => route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON(), title: '' }) }), { times: 1 });
    await food.fill('Salt');
    await page.getByLabel('Assigned to').selectOption({ label: 'Oto' });
    await food.press('Enter');
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(food).toHaveValue('Salt');
    await expect(page.getByLabel('Assigned to').locator('option:checked')).toHaveText('Oto');
});
