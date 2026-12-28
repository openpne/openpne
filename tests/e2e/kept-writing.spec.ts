import type { Page } from '@playwright/test';
import { expect, newGroup, test } from './fixtures';

const body = (page: Page) => page.getByRole('textbox', { name: 'Body' });

/** The browser asks before the page goes, and the member lets it. */
const letItGo = (page: Page) => page.on('dialog', (dialog) => void dialog.accept());

test('a diary being written comes back after a reload, formatted as it was, and is gone once it is posted', async ({ newMember }) => {
    const { page } = await newMember('Ines');
    letItGo(page);
    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Boats at dusk');
    await body(page).click();
    await page.keyboard.press('Control+b');
    await page.keyboard.type('Seven');
    await page.keyboard.press('Control+b');
    await page.keyboard.type(' of them.');
    await page.reload();

    await expect(page.getByText('Your unfinished writing is back.')).toBeVisible();
    await expect(page.getByLabel('Title')).toHaveValue('Boats at dusk');
    await expect(body(page).locator('strong')).toHaveText('Seven');
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    await page.waitForURL(/\/diary\/\d+/);

    await page.goto('/diary/new');
    await expect(body(page)).toBeVisible();
    // Longer than the form takes to ask the other tabs.
    await page.waitForTimeout(500);
    await expect(page.getByLabel('Title')).toHaveValue('');
    await expect(page.getByText('Your unfinished writing is back.')).toHaveCount(0);
});

test('a talk message not sent is there in a new tab after the old one closed, but not beside it', async ({ newMember }) => {
    const member = await newMember('Joao');
    const { page } = member;
    const group = newGroup('Rowing', member);
    const message = (of: Page) => of.getByLabel('Message', { exact: true });
    await page.goto(`/groups/${group}/talk`);
    await message(page).fill('Seven boats.');

    const beside = await page.context().newPage();
    await beside.goto(`/groups/${group}/talk`);
    await expect(message(beside)).toBeVisible();
    await beside.waitForTimeout(500);
    await expect(message(beside)).toHaveValue('');

    await page.close({ runBeforeUnload: false });
    await beside.reload();
    await expect(message(beside)).toHaveValue('Seven boats.');
});
