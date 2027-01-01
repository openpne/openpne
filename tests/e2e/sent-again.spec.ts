import { expect, loseTheNextAnswer, test } from './fixtures';

test('a diary and a comment sent again after a lost answer are there once, also after a reload', async ({ newMember }) => {
    const { page, id } = await newMember('Mara');
    page.on('dialog', (dialog) => void dialog.accept());
    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Once only');
    await page.getByRole('textbox', { name: 'Body' }).fill('Seven boats.');
    await loseTheNextAnswer(page, '/diary/create');
    const post = page.getByRole('button', { name: 'Post', exact: true });
    await post.click();
    await expect(page.getByRole('alertdialog')).toBeVisible();

    await page.reload();
    await expect(page.getByLabel('Title')).toHaveValue('Once only');
    await post.click();
    await page.waitForURL(/\/diary\/\d+/);

    const comment = page.locator('#comment_body');
    await comment.fill('Nice.');
    await loseTheNextAnswer(page, `${new URL(page.url()).pathname}/comment/create`);
    const send = page.locator('form').filter({ has: comment }).locator('[type=submit]');
    await send.click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(comment).toHaveValue('Nice.');
    await send.click();
    await expect(comment).toHaveValue('');
    await expect(page.getByText('Nice.', { exact: true })).toHaveCount(1);

    // Said again on purpose.
    await comment.fill('Nice.');
    await send.click();
    await expect(page.getByText('Nice.', { exact: true })).toHaveCount(2);

    await page.goto(`/diary/listMember/${id}`);
    await expect(page.getByText('Once only')).toHaveCount(1);
});

test('a message, and a reply on Classic, sent again after a lost answer are there once', async ({ newMember }) => {
    const other = await newMember('Nils');
    const { page } = await newMember('Oda');
    page.on('dialog', (dialog) => void dialog.accept());
    await page.goto(`/messages/${other.id}`);
    const message = page.getByLabel('Message', { exact: true });
    await message.fill('Are you there?');
    await loseTheNextAnswer(page, `/messages/${other.id}`);
    await message.press('Control+Enter');
    await expect(page.getByRole('alert').first()).toBeVisible();
    await expect(message).toHaveValue('Are you there?');
    await page.reload();
    await expect(message).toHaveValue('Are you there?');
    await message.press('Control+Enter');
    await expect(message).toHaveValue('');
    await expect(page.locator('[data-conversation-message-id]')).toHaveCount(1);
    await message.fill('Are you there?');
    // A press is not taken while the one before is on its way.
    await expect(page.getByRole('button', { name: 'Send', exact: true })).toBeEnabled();
    await message.press('Control+Enter');
    await expect(page.locator('[data-conversation-message-id]')).toHaveCount(2);

    await page.goto('/member/config');
    await page.evaluate(async () => {
        const token = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)![1]!);
        await fetch('/member/config/surface', { method: 'POST', headers: { 'X-XSRF-TOKEN': token, 'Content-Type': 'application/json' }, body: JSON.stringify({ preferred_surface: 'classic' }) });
        await fetch('/timeline/create', { method: 'POST', headers: { 'X-XSRF-TOKEN': token, 'Content-Type': 'application/json' }, body: JSON.stringify({ body: 'Seven boats.', visibility: 1 }) });
    });
    await page.goto('/timeline');
    // Other tests write there as well.
    const id = await page.locator('.timeline-post').filter({ hasText: 'Oda' }).filter({ hasText: 'Seven boats.' }).first().getAttribute('data-timeline-id');
    const row = page.locator(`.timeline-post[data-timeline-id="${id}"]`);
    const reply = row.locator('[data-timeline-reply] input[name="body"]');
    const send = row.locator('[data-timeline-reply] button[type="submit"]');
    await row.locator('.timeline-comment-link').click();
    await reply.fill('Eight.');
    await loseTheNextAnswer(page, `/timeline/${id}/reply`);
    await send.click();
    await expect(row.getByRole('alert')).toHaveText('Failed to post.');
    await send.click();
    await expect(reply).toHaveValue('');
    await reply.fill('Eight.');
    await send.click();
    await expect(reply).toHaveValue('');
    await page.reload();
    await expect(row.locator('.timeline-post-comment')).toHaveCount(2);
});
