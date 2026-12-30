import { expect, newGroup, test } from './fixtures';

test.use({ contextOptions: { viewport: { width: 390, height: 420 }, isMobile: true, hasTouch: true } });

test('a message held under a finger offers every action whole, the ones below by scrolling', async ({ newMember }) => {
    const { page, ...vera } = await newMember('Vera');
    const group = newGroup('Kite flyers', vera);

    await page.goto(`/groups/${group}/talk`);
    await page.getByRole('textbox', { name: 'Message' }).fill('Wind from the west');
    await page.getByRole('button', { name: 'Send' }).click();
    const message = page.locator('[data-talk-message-id]').filter({ hasText: 'Wind from the west' });
    await expect(message).toBeVisible();

    const box = (await message.getByText('Wind from the west').boundingBox())!;
    const finger = await page.context().newCDPSession(page);
    await finger.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: box.x + 5, y: box.y + 5 }] });
    const sheet = page.getByRole('dialog', { name: 'Message actions' });
    await expect(sheet).toBeVisible();
    await finger.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

    // More than fits, or nothing below is tried.
    expect(await sheet.evaluate((element) => element.scrollHeight > element.clientHeight)).toBe(true);
    // Not by toBeInViewport: it would scroll an action into a frame that no finger can scroll.
    const cut = await sheet.getByRole('button').evaluateAll((buttons) =>
        buttons
            .filter((button) => {
                const frame = button.parentElement!.getBoundingClientRect();
                const own = button.getBoundingClientRect();

                return getComputedStyle(button.parentElement!).overflowY === 'hidden' && (own.bottom > frame.bottom + 1 || own.top < frame.top - 1);
            })
            .map((button) => button.textContent),
    );
    expect(cut).toEqual([]);

    await sheet.evaluate((element) => element.scrollTo(0, element.scrollHeight));
    await sheet.getByRole('button', { name: 'Delete message' }).click();
    await expect(page.getByRole('dialog', { name: 'Message actions' })).toBeHidden();
    await expect(page.getByRole('dialog').or(page.getByRole('alertdialog'))).toBeVisible();
});

test('with text set twice as large the reactions of the sheet stand apart', async ({ newMember }) => {
    const { page, ...wim } = await newMember('Wim');
    const group = newGroup('Early birds', wim);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`/groups/${group}/talk`);
    await page.addStyleTag({ content: 'html { text-size-adjust: 200%; -webkit-text-size-adjust: 200%; }' });
    await page.getByRole('textbox', { name: 'Message' }).fill('Up at five');
    await page.getByRole('button', { name: 'Send' }).click();
    const words = page.locator('[data-talk-message-id]').getByText('Up at five');
    const box = (await words.boundingBox())!;
    const finger = await page.context().newCDPSession(page);
    await finger.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: box.x + 5, y: box.y + 5 }] });
    const sheet = page.getByRole('dialog', { name: 'Message actions' });
    await expect(sheet).toBeVisible();
    await finger.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

    const emoji = await sheet.locator('button[aria-pressed]').evaluateAll((buttons) => buttons.map((button) => ({ needs: button.scrollWidth, has: button.clientWidth })));
    expect(emoji.length).toBeGreaterThan(4);
    expect(emoji.filter(({ needs, has }) => needs > has)).toEqual([]);
});

test.describe('under a cursor', () => {
    test.use({ contextOptions: { viewport: { width: 1280, height: 800 } } });

    test('the bar leaves with the mouse after its menu was used, and comes back for the keyboard', async ({ newMember }) => {
        const { page, ...tia } = await newMember('Tia');
        const group = newGroup('Slow readers', tia);
        await page.goto(`/groups/${group}/talk`);
        await page.getByRole('textbox', { name: 'Message' }).fill('Chapter four by Friday');
        await page.getByRole('button', { name: 'Send' }).click();
        const message = page.locator('[data-talk-message-id]').filter({ hasText: 'Chapter four' });
        const bar = message.getByRole('toolbar');

        await message.hover();
        await message.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Read later' }).click();
        await expect(message.getByRole('link', { name: 'Read later' })).toBeVisible();
        await expect(message.getByRole('button', { name: 'More actions' })).toBeFocused();
        await page.mouse.move(5, 5);
        await expect(bar).toHaveCSS('opacity', '0');

        await page.keyboard.press('ArrowLeft');
        await expect(bar).toHaveCSS('opacity', '1');
    });
});
