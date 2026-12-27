import { expect, test } from './fixtures';

test('a diary is written, formatted and posted without leaving the keyboard', async ({ newMember }) => {
    const { page } = await newMember('Kei');
    await page.goto('/diary/new');
    const title = page.getByLabel('Title');
    const body = page.getByRole('textbox', { name: 'Body' });
    await expect(body).toBeVisible();
    await expect(title).toBeFocused();
    await page.keyboard.type('Low tide');
    await page.keyboard.press('Tab');
    await expect(body).toBeFocused();
    await page.keyboard.type('Mind the rocks.');

    // The row of formatting buttons is one stop.
    await page.keyboard.press('Tab');
    await expect(page.getByRole('button', { name: 'Bold' })).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(page.getByRole('button', { name: 'Italic' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.getByRole('button', { name: 'Change input method' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.getByLabel('Visibility')).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Shift+Tab');
    await expect(page.getByRole('button', { name: 'Italic' })).toBeFocused();

    // Enter in the title goes on to the text, and sends nothing though there is one.
    await title.focus();
    await page.keyboard.press('Enter');
    await expect(body).toBeFocused();
    await expect(page).toHaveURL(/\/diary\/new$/);
    await page.keyboard.press('Control+Enter');
    await expect(page.getByRole('heading', { name: 'Low tide' })).toBeVisible();

    const comment = page.getByRole('textbox', { name: 'Comment' });
    await comment.fill('See you there');
    await comment.press('Control+Enter');
    await expect(page.getByRole('listitem').filter({ hasText: 'See you there' })).toBeVisible();
    await expect(comment).toHaveValue('');
    await expect(comment).toBeFocused();
});

test('attachments are taken off one after the other from the keyboard', async ({ newMember }) => {
    const { page } = await newMember('Rin');
    await page.goto('/diary/new');
    const files = ['one.txt', 'two.txt', 'three.txt'].map((name) => ({ name, mimeType: 'text/plain', buffer: Buffer.from(name) }));
    await page.getByLabel('Attachments').setInputFiles(files);
    await page.getByRole('button', { name: 'Remove one.txt' }).press('Enter');
    await expect(page.getByRole('button', { name: 'Remove two.txt' })).toBeFocused();
    // Held down, it takes off no more than one.
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(page.getByRole('button', { name: 'Remove three.txt' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('button', { name: /^Remove/ })).toHaveCount(0);
    await expect(page.getByLabel('Attachments')).toBeFocused();
});

test('Enter in the title waits for an editor that is still loading, and never reaches the visibility', async ({ newMember }) => {
    const { page } = await newMember('Moe');
    let arrive = () => {};
    const arrived = new Promise<void>((resolve) => (arrive = resolve));
    await page.route(/\/rich-text-editor-[^/]*\.js/, async (route) => {
        await arrived;
        await route.continue();
    });
    await page.goto('/diary/new');
    await expect(page.getByLabel('Title')).toBeFocused();
    const visibility = await page.getByLabel('Visibility').inputValue();
    await page.keyboard.type('Low tide');
    await page.keyboard.press('Enter');
    await expect(page.getByText('Loading editor…')).toBeFocused();
    await page.keyboard.type('We went');
    arrive();
    await expect(page.getByRole('textbox', { name: 'Body' })).toBeFocused();
    await expect(page.getByLabel('Visibility')).toHaveValue(visibility);
});

test('the buttons that change a table are reached from inside it', async ({ newMember }) => {
    const { page } = await newMember('Sho');
    await page.goto('/diary/new');
    const body = page.getByRole('textbox', { name: 'Body' });
    await body.click();
    await page.getByRole('button', { name: 'Table' }).click();
    await page.getByRole('menuitem', { name: 'Insert table' }).click();
    await expect(body.locator('tr')).toHaveCount(3);
    await body.focus();
    await page.keyboard.press('Shift+Tab');
    await expect(page.getByRole('toolbar').getByRole('button', { name: 'Table' })).toBeFocused();
    await page.keyboard.press('Enter');
    await page.getByRole('menuitem', { name: 'Add row' }).press('Enter');
    await expect(body.locator('tr')).toHaveCount(4);
});

test('Ctrl+Enter with names on offer takes the name, and sends the next time', async ({ newMember }) => {
    await newMember('Wakana');
    const { page } = await newMember('Taro');
    await page.goto('/timeline/new');
    const body = page.getByLabel('Body');
    await body.pressSequentially('thanks @Waka');
    await expect(page.getByRole('option').first()).toBeVisible();
    await page.keyboard.press('Control+Enter');
    await expect(body).toHaveValue(/^thanks @Wakana.* $/);
    await page.keyboard.press('Control+Enter');
    await expect(page).not.toHaveURL(/\/timeline\/new$/);
});

test.describe('on a phone', () => {
    test.use({ contextOptions: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } });

    test('a page to write on opens without asking for the keyboard', async ({ newMember }) => {
        const { page } = await newMember('Aya');
        await page.goto('/timeline/new');
        await expect(page.getByLabel('Body')).toBeVisible();
        await expect(page.getByLabel('Body')).not.toBeFocused();
    });
});
