import type { Page } from '@playwright/test';
import { expect, seed, test } from './fixtures';

test('the author takes a link card off an entry for every reader, and puts it back', async ({ newMember }) => {
    const wim = await newMember('Wim');
    const xenia = await newMember('Xenia');

    seed('link-card', 'https://harbour.example/lighthouse', 'The lighthouse road');
    await wim.page.goto('/diary/new');
    await wim.page.getByLabel('Title').fill('Where I went');
    await wim.page.getByRole('textbox', { name: 'Body' }).pressSequentially('Closed until May: https://harbour.example/lighthouse ');
    await wim.page.getByRole('button', { name: 'Post' }).click();
    await expect(wim.page.getByRole('heading', { name: 'Where I went' })).toBeVisible();
    const entry = wim.page.url();

    const card = (page: Page) => page.getByRole('main').getByRole('link', { name: /The lighthouse road/ });
    await xenia.page.goto(entry);
    await expect(card(xenia.page)).toBeVisible();
    await expect(xenia.page.getByRole('button', { name: 'Hide link preview' })).toHaveCount(0);

    await wim.page.getByRole('button', { name: 'Hide link preview' }).click();
    await expect(wim.page.getByRole('button', { name: 'Show link preview' })).toBeVisible();
    await expect(card(wim.page)).toHaveCount(0);
    await xenia.page.reload();
    await expect(xenia.page.getByRole('heading', { name: 'Where I went' })).toBeVisible();
    await expect(card(xenia.page)).toHaveCount(0);

    await wim.page.reload();
    await wim.page.getByRole('button', { name: 'Show link preview' }).click();
    await expect(card(wim.page)).toBeVisible();
    await xenia.page.reload();
    await expect(card(xenia.page)).toBeVisible();
});
