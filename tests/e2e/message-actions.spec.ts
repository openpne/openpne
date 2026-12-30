import { expect, newGroup, test } from './fixtures';

test.use({ contextOptions: { viewport: { width: 390, height: 700 }, isMobile: true, hasTouch: true } });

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
