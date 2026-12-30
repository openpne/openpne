import { expect, newGroup, test } from './fixtures';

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
    await expect(gil.page.getByRole('textbox', { name: 'Message' })).toBeVisible();
    await expect(gil.page).toHaveTitle(/Talk - Night sky watchers - /);
    await hana.page.goto(`${group}/talk`);
    await hana.page.getByRole('textbox', { name: 'Message' }).fill('Clear skies tonight');
    await hana.page.getByRole('button', { name: 'Send' }).click();
    await expect(hana.page.getByRole('listitem').filter({ hasText: 'Clear skies tonight' })).toBeVisible();
    await expect(gil.page.getByRole('listitem').filter({ hasText: 'Clear skies tonight' })).toBeVisible({ timeout: 30_000 });
});

test('on a phone the talk field has the room of Send until there is something to send', async ({ newMember }) => {
    const { page, ...kai } = await newMember('Kai');
    const group = newGroup('River walkers', kai);
    await page.setViewportSize({ width: 320, height: 640 });
    await page.goto(`/groups/${group}/talk`);

    const field = page.getByRole('textbox', { name: 'Message' });
    const send = page.getByRole('button', { name: 'Send' });
    const width = async () => (await field.boundingBox())!.width;
    await expect(send).toBeHidden();
    const resting = await width();
    expect(resting).toBeGreaterThan(220);

    await field.pressSequentially('Shall we meet at the bridge and walk down to the sea on Saturday?');
    await expect(send).toBeVisible();
    await expect(field).toBeFocused();
    expect(await width()).toBeGreaterThan(170);
    // What is written does not run under the sticker button standing in the field.
    const stickers = (await page.getByRole('button', { name: 'Stickers' }).boundingBox())!;
    const text = await field.evaluate((el) => el.getBoundingClientRect().right - parseFloat(getComputedStyle(el).paddingRight));
    expect(text).toBeLessThanOrEqual(stickers.x + 1);

    // Past the field's ceiling, the end being written stays in sight.
    await field.fill('Bring water and a hat. '.repeat(16));
    // The browser brings in the caret, not the field's padding under it, so up to that and the leading stays below.
    expect(await field.evaluate((el) => el.scrollHeight - el.clientHeight - el.scrollTop)).toBeLessThan(16);

    await field.press('Control+Enter');
    await expect(send).toBeHidden();
    await expect(field).toBeFocused();
    // With nothing to send the key neither sends nor begins a line.
    await field.press('Control+Enter');
    await expect(field).toHaveValue('');
    expect(await width()).toBe(resting);
    await expect(page.locator('[data-talk-message-id]')).toHaveCount(1);
});
