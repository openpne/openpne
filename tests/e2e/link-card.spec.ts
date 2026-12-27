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

test('each line of an entry that is only an address has a card, and one is taken off alone', async ({ newMember }) => {
    const yuna = await newMember('Yuna');

    seed('link-card', 'https://harbour.example/pier', 'The long pier');
    seed('link-card', 'https://harbour.example/market', 'The fish market');
    await yuna.page.goto('/diary/new');
    await yuna.page.getByLabel('Title').fill('Two places');
    const body = yuna.page.getByRole('textbox', { name: 'Body' });
    for (const line of ['First here:', 'https://harbour.example/pier', 'Then here:', 'https://harbour.example/market', 'And home.']) {
        await body.pressSequentially(line);
        await body.press('Enter');
    }
    await yuna.page.getByRole('button', { name: 'Post' }).click();
    await expect(yuna.page.getByRole('heading', { name: 'Two places' })).toBeVisible();

    const main = yuna.page.getByRole('main');
    await expect(main).toContainText(/First here:.*The long pier.*Then here:.*The fish market.*And home\./s);
    await yuna.page.getByRole('button', { name: 'Hide link preview' }).nth(1).click();
    await expect(yuna.page.getByRole('button', { name: 'Show link preview' })).toBeFocused();
    await yuna.page.reload();
    await expect(main).toContainText(/The long pier.*Then here:.*https:\/\/harbour\.example\/market.*And home\./s);
    await expect(main.getByText('The fish market')).toHaveCount(0);
});
