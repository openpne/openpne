import type { Page, Route } from '@playwright/test';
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
    await theirs.getByRole('button', { name: 'Assigned to: Nobody yet (Book the hall)' }).click();
    await theirs.getByRole('dialog', { name: 'Assigned to' }).getByRole('button', { name: 'You' }).click();
    await expect(theirs.getByRole('button', { name: 'Assigned to: You (Book the hall)' })).toBeVisible();
    await theirs.waitForLoadState('networkidle');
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
    const line = page.getByRole('textbox', { name: 'Add to Your to-dos' });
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
    await theirs.getByRole('button', { name: 'Assigned to: Nobody yet (Print the notes)' }).click();
    await theirs.getByRole('dialog', { name: 'Assigned to' }).getByRole('button', { name: 'You' }).click();
    await expect(theirs.getByRole('button', { name: 'Assigned to: You (Print the notes)' })).toBeVisible();
    await theirs.waitForLoadState('networkidle');

    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Assigned to: Max (Print the notes)' })).toBeVisible();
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
    for (const title of ['Book the hut', LONG, 'Buy a map']) {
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
    const line = page.getByRole('textbox', { name: 'Add to Your to-dos' });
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
    expect(await page.getByRole('checkbox').evaluateAll((boxes) => boxes.map((box) => box.getAttribute('aria-label')))).toEqual(['Done: Bread', 'Done: Eggs', 'Done: Milk']);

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

test('a line written while something is ticked is saved, and one that comes back does with who does it', async ({ newMember }) => {
    const { page, ...nia } = await newMember('Nia');
    const oto = await newMember('Oto');
    const group = newGroup('Kite makers', nia, oto);
    await addList(page, group, 'Food');
    const food = page.getByRole('textbox', { name: 'Add to Food' });
    await page.route(`**/groups/${group}/todo`, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 300));
        await route.continue();
    });
    await food.fill('Rice');
    await food.press('Enter');
    await expect(page.getByRole('checkbox')).toHaveCount(1);
    await food.fill('Tea');
    await food.press('Enter');
    await page.getByRole('checkbox', { name: 'Done: Rice' }).click();
    await expect(page.getByRole('checkbox', { name: 'Done: Tea' })).toHaveCount(1);
    await expect(page.getByRole('checkbox', { name: 'Done: Rice' })).toBeChecked();

    await page.unrouteAll({ behavior: 'wait' });
    await page.route(`**/groups/${group}/todo`, (route) => route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON(), title: '' }) }), { times: 1 });
    await food.fill('Salt');
    await page.getByRole('combobox', { name: 'Assigned to' }).selectOption({ label: 'Oto' });
    await food.press('Enter');
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(food).toHaveValue('Salt');
    await expect(page.getByRole('combobox', { name: 'Assigned to' }).locator('option:checked')).toHaveText('Oto');
});

async function addList(page: Page, group: number, name: string, plain = false): Promise<void> {
    await page.goto(`/groups/${group}/todo`);
    // Beside the lists there are, or on the page of a group that has none.
    const lists = page.getByRole('button', { name: 'Lists', exact: true });
    await expect(lists.or(page.getByRole('button', { name: 'Add a list' }))).toBeVisible();
    if (await lists.isVisible()) {
        await lists.click();
    }
    await page.getByRole('button', { name: 'Add a list' }).click();
    await page.getByLabel('Name of the list').fill(name);
    if (plain) {
        await page.getByLabel(/^Use people and days/).uncheck();
    }
    await page.getByRole('dialog').getByRole('button', { name: 'Add' }).click();
    await expect(page.getByRole('heading', { name })).toBeVisible();
}

async function add(page: Page, list: string, title: string): Promise<void> {
    await page.getByRole('textbox', { name: `Add to ${list}` }).fill(title);
    await page.keyboard.press('Enter');
    await expect(page.getByRole('checkbox', { name: `Done: ${title}` })).toBeVisible();
}

const titles = (page: Page) => page.getByRole('checkbox').evaluateAll((boxes) => boxes.map((box) => box.getAttribute('aria-label')?.replace('Done: ', '')));

test('a shopping list is filled from a message, put in the order of the shop, and ticked by two at once', async ({ newMember }) => {
    const { page, ...pia } = await newMember('Pia');
    const { page: theirs, ...quin } = await newMember('Quin');
    const group = newGroup('Household', pia, quin);
    await addList(page, group, 'Shopping', true);
    const line = page.getByRole('textbox', { name: 'Add to Shopping' });
    await line.focus();
    await line.evaluate((field) => {
        const clipboardData = new DataTransfer();
        clipboardData.setData('text', '- Milk\n- 1/9 Eggs\n\n- Bread\n');
        field.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }));
    });
    // A list with no days keeps what is written of one.
    await expect.poll(() => titles(page)).toEqual(['Milk', '1/9 Eggs', 'Bread']);

    await page.getByRole('button', { name: 'Reorder', exact: true }).click();
    const from = (await page.getByRole('button', { name: 'Move Bread' }).boundingBox())!;
    const to = (await page.getByRole('button', { name: 'Move Milk' }).boundingBox())!;
    await page.mouse.move(from.x + 20, from.y + 20);
    await page.mouse.down();
    await page.mouse.move(from.x + 20, from.y - 10, { steps: 3 });
    await page.mouse.move(to.x + 20, to.y + 10, { steps: 5 });
    await page.mouse.up();
    // While the first is being saved.
    await page.getByRole('button', { name: 'Move Milk' }).press('ArrowDown');
    await page.getByRole('button', { name: 'Done', exact: true }).click();
    await expect.poll(() => titles(page)).toEqual(['Bread', '1/9 Eggs', 'Milk']);
    await page.waitForLoadState('networkidle');

    // From the menu's page, which has the lists of every group and opens the last one again.
    await theirs.goto('/todo');
    await theirs.getByRole('navigation', { name: 'Lists' }).getByRole('link', { name: /Shopping/ }).click();
    await expect.poll(() => titles(theirs)).toEqual(['Bread', '1/9 Eggs', 'Milk']);
    await theirs.goto('/todo');
    await theirs.getByRole('checkbox', { name: 'Done: Milk' }).click();
    // The open page asks every 10 seconds.
    await expect(page.getByRole('checkbox', { name: 'Done: Milk' })).toBeChecked({ timeout: 20_000 });

    // Bought before, it is a press away, and goes back to its place.
    await page.reload();
    await expect.poll(() => titles(page)).toEqual(['Bread', '1/9 Eggs']);
    await line.fill('Bread');
    await expect(page.getByText('"Bread" is on the list already.')).toBeVisible();
    // Another list opened would lose the line, as another page would.
    await page.getByRole('button', { name: 'Lists', exact: true }).click();
    await page.getByRole('dialog').getByRole('link', { name: 'Your to-dos' }).click();
    await page.getByRole('button', { name: 'Keep writing' }).click();
    await page.keyboard.press('Escape');
    await expect(line).toHaveValue('Bread');
    await line.fill('');
    await page.getByRole('button', { name: 'Milk', exact: true }).click();
    await expect.poll(() => titles(page)).toEqual(['Bread', '1/9 Eggs', 'Milk']);
});

test('the list that is open stays open, and a form stays that of its list', async ({ newMember }) => {
    const { page, ...rae } = await newMember('Rae');
    const { page: theirs, ...sol } = await newMember('Sol');
    const group = newGroup('Lodge keepers', rae, sol);
    await addList(page, group, 'Shopping', true);
    await add(page, 'Shopping', 'Milk');
    await addList(page, group, 'Festival');
    const strip = page.getByRole('navigation', { name: 'Lists' });

    // The answer to the tick comes after another list was opened and written in.
    await strip.getByRole('link', { name: /Shopping/ }).click();
    const answer = page.waitForResponse((response) => response.url().endsWith('/done'));
    await page.route('**/done', async (route) => {
        await new Promise((done) => setTimeout(done, 1500));
        await route.continue();
    });
    await page.getByRole('checkbox', { name: 'Done: Milk' }).click();
    await strip.getByRole('link', { name: /Festival/ }).click();
    const line = page.getByRole('textbox', { name: 'Add to Festival' });
    await line.fill('Ask the band');
    await answer;
    await page.waitForLoadState('networkidle');
    await expect(line).toHaveValue('Ask the band');

    // Another tab of the same browser has another list open.
    await theirs.goto(`/groups/${group}/todo`);
    await expect(theirs).toHaveURL(/\/todo\/lists\/\d+$/);
    const other = await theirs.context().newPage();
    await other.goto(`/groups/${group}/todo`);
    await other.getByRole('navigation', { name: 'Lists' }).getByRole('link', { name: /Festival/ }).click();
    await expect(other.getByRole('textbox', { name: 'Add to Festival' })).toBeVisible();
    await add(theirs, 'Shopping', 'Bread');

    await theirs.getByRole('button', { name: 'Edit the list Shopping' }).click();
    await theirs.getByLabel('Name of the list').fill('Weekly shopping');
    await other.goto(`/groups/${group}/todo`);
    // It opens on the list that the first tab has just added to.
    await other.getByRole('button', { name: 'Edit the list Shopping' }).click();
    await other.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();
    await other.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(other.getByRole('link', { name: /Shopping/ })).toHaveCount(0);
    await expect(theirs.getByRole('link', { name: /Shopping/, includeHidden: true })).toHaveCount(0, { timeout: 20_000 });
    await theirs.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(theirs.getByRole('dialog').getByText('Someone has deleted this list.')).toBeVisible();
    await expect(strip.getByRole('link', { name: /Weekly/ })).toHaveCount(0);
});
