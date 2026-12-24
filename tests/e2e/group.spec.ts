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

test('on a phone the talk field takes the room of the buttons beside it while it is written in', async ({ newMember }) => {
    const { page } = await newMember('Kai');
    await page.setViewportSize({ width: 320, height: 640 });
    await page.goto('/groups/edit');
    await page.getByLabel('Name').fill('River walkers');
    await page.getByRole('button', { name: 'Create' }).click();
    await expect(page.getByRole('heading', { name: 'River walkers' })).toBeVisible();
    await page.goto(`${new URL(page.url()).pathname}/talk`);

    const field = page.getByLabel('Message');
    const attach = page.getByRole('button', { name: 'Attach a file' });
    const size = async () => (await field.boundingBox())!;
    const resting = await size();
    await field.fill('Shall we meet at the bridge and walk down to the sea on Saturday?');
    await expect(attach).toBeHidden();
    const writing = await size();
    expect(writing.width).toBeGreaterThan(resting.width + 60);

    // The buttons take their room back, and the text, wrapped anew, is still all in sight.
    await page.getByRole('button', { name: 'Show the buttons' }).click();
    await expect(attach).toBeVisible();
    await expect(field).toBeFocused();
    await expect.poll(async () => (await size()).height).toBeGreaterThan(writing.height);

    // Past the field's ceiling, the end being written stays in sight.
    await field.fill('Bring water and a hat. '.repeat(16));
    await page.getByRole('button', { name: 'Show the buttons' }).click();
    expect(await field.evaluate((el) => el.scrollHeight - el.clientHeight - el.scrollTop)).toBeLessThan(2);

    await page.setViewportSize({ width: 1280, height: 800 });
    await field.press('End');
    await field.pressSequentially('!');
    await expect(attach).toBeVisible();
    await expect(page.getByRole('button', { name: 'Show the buttons' })).toBeHidden();
});
