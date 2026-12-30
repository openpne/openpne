import type { Page } from '@playwright/test';
import { expect, newGroup, test } from './fixtures';

const fromButton = (page: Page) => page.getByRole('button', { name: 'Attach a poll' }).click();

async function fromAddMenu(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Add to the message' }).click();
    await page.getByRole('menuitem', { name: 'Poll' }).click();
}

async function writePoll(page: Page, question: string, choices: string[], begin = fromButton): Promise<void> {
    await begin(page);
    const dialog = page.getByRole('dialog', { name: 'Attach a poll' });
    await dialog.getByLabel('Question').fill(question);
    for (const [index, choice] of choices.entries()) {
        await dialog.getByLabel(`Choice ${index + 1}`, { exact: true }).fill(choice);
    }
    await dialog.getByRole('button', { name: 'Attach', exact: true }).click();
    await expect(dialog).toBeHidden();
}

test('a poll goes out with a diary entry, a reader votes and votes again, and its author sees who chose what', async ({ newMember }) => {
    const lea = await newMember('Lea');
    const max = await newMember('Max');
    const question = 'Which day suits you?';

    await lea.page.goto('/diary/new');
    await lea.page.getByLabel('Title').fill('Our next walk');
    await writePoll(lea.page, question, ['Saturday', 'Sunday']);
    // The focus comes back a moment after the dialog is gone: a space typed before that would press Edit.
    await expect(lea.page.getByRole('button', { name: 'Edit', exact: true })).toBeFocused();
    // The dialog has a form of its own inside this one, which it must not send.
    await expect(lea.page.getByLabel('Title')).toHaveValue('Our next walk');
    await lea.page.getByRole('textbox', { name: 'Body' }).pressSequentially('Tell me below.');
    await lea.page.getByRole('button', { name: 'Post' }).click();
    const own = lea.page.getByRole('group', { name: `Poll: ${question}` });
    await expect(own).toContainText('No votes yet');

    await max.page.goto(lea.page.url());
    const poll = max.page.getByRole('group', { name: `Poll: ${question}` });
    const saturday = poll.getByRole('button', { name: /^Saturday/ });
    const sunday = poll.getByRole('button', { name: /^Sunday/ });
    for (const choice of [saturday, sunday]) {
        const saved = max.page.waitForResponse((response) => response.url().endsWith('/vote'));
        await choice.click();
        await expect(choice).toHaveAttribute('aria-pressed', 'true');
        await saved;
    }
    // As the server has it: one choice each, so the second vote took the first one's place.
    await max.page.reload();
    await expect(sunday).toHaveAttribute('aria-pressed', 'true');
    await expect(saturday).toHaveAttribute('aria-pressed', 'false');
    await expect(poll).toContainText('1 person voted');

    await lea.page.reload();
    await own.getByRole('button', { name: 'See who chose' }).click();
    const voters = lea.page.getByRole('dialog', { name: question }).locator('section');
    await expect(voters.filter({ hasText: 'Sunday' }).getByRole('link', { name: 'Max' })).toBeVisible();
    await expect(voters.filter({ hasText: 'Saturday' }).getByRole('link')).toHaveCount(0);
    await lea.page.getByRole('button', { name: 'Close' }).click();
    await own.getByRole('button', { name: 'Poll actions' }).click();
    await lea.page.getByRole('menuitem', { name: 'End the poll' }).click();
    await expect(own).toContainText('Ended');

    await max.page.reload();
    await expect(poll).toContainText('Ended');
    await expect(sunday).toBeHidden();
});

test('a poll is sent to the talk of a group and voted on there', async ({ newMember }) => {
    const nao = await newMember('Nao');
    const ola = await newMember('Ola');
    const group = newGroup('Board game evenings', nao, ola);

    await nao.page.goto(`/groups/${group}/talk`);
    await writePoll(nao.page, 'What shall we play?', ['Go', 'Chess'], fromAddMenu);
    await expect(nao.page.getByRole('button', { name: 'Add to the message' })).toBeFocused();
    await nao.page.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(nao.page.getByRole('group', { name: 'Poll: What shall we play?' })).toBeVisible();

    await ola.page.goto(`/groups/${group}/talk`);
    const poll = ola.page.getByRole('group', { name: 'Poll: What shall we play?' });
    const saved = ola.page.waitForResponse((response) => response.url().endsWith('/vote'));
    await poll.getByRole('button', { name: /^Go/ }).click();
    await saved;
    await ola.page.reload();
    await expect(poll).toContainText('1 person voted');
    await expect(poll.getByRole('button', { name: /^Go/ })).toHaveAttribute('aria-pressed', 'true');
});

test('Tab goes from choice to choice and on to adding one, and the buttons that remove a choice stay in reach', async ({ newMember }) => {
    const { page } = await newMember('Quin');
    await page.goto('/diary/new');
    await page.getByRole('button', { name: 'Attach a poll' }).click();
    const dialog = page.getByRole('dialog', { name: 'Attach a poll' });
    const choice = (number: number) => dialog.getByLabel(`Choice ${number}`, { exact: true });
    const remove = (number: number) => dialog.getByRole('button', { name: `Remove choice ${number}`, exact: true });
    await choice(1).click();
    for (const [index, word] of ['Friday', 'Saturday', 'Sunday'].entries()) {
        await expect(choice(index + 1)).toBeFocused();
        await page.keyboard.type(word);
        await page.keyboard.press('Tab');
    }
    await expect(dialog.getByRole('button', { name: 'Add a choice' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(choice(4)).toBeFocused();

    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await expect(remove(1)).toBeFocused();
    for (const number of [1, 2, 3, 4]) {
        const [field, button] = [(await choice(number).boundingBox())!, (await remove(number).boundingBox())!];
        expect(button.x).toBeGreaterThanOrEqual(field.x + field.width);
        expect(button.y + button.height / 2).toBeCloseTo(field.y + field.height / 2, 0);
    }
    await page.keyboard.press('Enter');
    await expect(choice(1)).toHaveValue('Saturday');
    await expect(choice(4)).toHaveCount(0);
});

test('a poll left half-written waits while the choices are copied from the page, and takes them at once', async ({ newMember }) => {
    const rui = await newMember('Rui');
    const { page } = rui;
    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Lunch on Friday');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Curry, soba or pizza?');
    await page.getByRole('button', { name: 'Post' }).click();
    // The form just left has a button of the same name.
    await expect(page.getByRole('button', { name: 'Post comment' })).toBeVisible();
    await page.getByRole('button', { name: 'Attach a poll' }).click();
    const dialog = page.getByRole('dialog', { name: 'Attach a poll' });
    await dialog.getByLabel('Question').fill('What shall we eat?');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.getByText('An unfinished poll, not attached yet')).toBeVisible();

    await page.getByRole('button', { name: 'Continue writing' }).click();
    await expect(dialog.getByLabel('Question')).toHaveValue('What shall we eat?');
    await dialog.getByRole('button', { name: 'Write them all at once' }).click();
    await expect(dialog.getByLabel('Choices, one a line')).toBeFocused();
    await page.keyboard.insertText('Curry\nSoba\n\nPizza\n');
    await dialog.getByRole('button', { name: 'Attach', exact: true }).click();
    await page.getByRole('button', { name: 'Post comment' }).click();
    await expect(page.getByRole('group', { name: 'Poll: What shall we eat?' }).getByRole('button', { name: /^(Curry|Soba|Pizza)/ })).toHaveCount(3);
});

test('the poll dialog opens ready to type in, and closed gives the focus back', async ({ newMember }) => {
    const { page } = await newMember('Mia');
    await page.goto('/diary/new');
    await page.getByRole('button', { name: 'Attach a poll' }).click();
    await expect(page.getByRole('dialog', { name: 'Attach a poll' }).getByLabel('Question')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Attach a poll' })).toBeFocused();
    // Reopened from its row, which Cancel and the discard take away, it goes to the button that begins one.
    for (const leave of ['Cancel', 'Discard the unfinished poll']) {
        await page.getByRole('button', { name: 'Attach a poll' }).click();
        await page.getByLabel('Question').fill('Which day?');
        await page.keyboard.press('Escape');
        await expect(page.getByRole('button', { name: 'Continue writing' })).toBeFocused();
        if (leave === 'Cancel') {
            await page.keyboard.press('Enter');
        }
        await page.getByRole('button', { name: leave }).click();
        await expect(page.getByRole('button', { name: 'Attach a poll' })).toBeFocused();
    }
    await writePoll(page, 'Which day?', ['Saturday', 'Sunday']);
    await expect(page.getByRole('button', { name: 'Edit', exact: true })).toBeFocused();
});

test.describe('on a phone', () => {
    test.use({ contextOptions: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } });

    test('the poll dialog opens whole, with no field asking for the keyboard', async ({ newMember }) => {
        const { page } = await newMember('Noa');
        await page.goto('/diary/new');
        await page.getByRole('button', { name: 'Attach a poll' }).tap();
        const dialog = page.getByRole('dialog', { name: 'Attach a poll' });
        await expect(dialog).toBeFocused();
        await expect(dialog.getByRole('button', { name: 'Attach', exact: true })).toBeInViewport({ ratio: 1 });
        await page.keyboard.press('Tab');
        await expect(dialog.getByLabel('Question')).toBeFocused();
    });
});
