import { expect, test } from './fixtures';

test("a reaction the administrator made is given to a diary entry with its effect, and its author sees it", async ({ newAdministrator, newMember }) => {
    const admin = await newAdministrator('Ruth');
    const sam = await newMember('Sam');

    await admin.page.goto('/admin/site-reactions/create');
    await admin.page.getByRole('textbox', { name: 'Word' }).fill('Bravo');
    await admin.page.getByLabel('Effect when pressed').selectOption('Confetti');
    await admin.page.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(admin.page).toHaveURL(/\/admin\/site-reactions$/);

    await sam.page.goto('/diary/new');
    await sam.page.getByLabel('Title').fill('I swam across the lake');
    await sam.page.getByRole('textbox', { name: 'Body' }).pressSequentially('All the way.');
    await sam.page.getByRole('button', { name: 'Post' }).click();
    await expect(sam.page.getByRole('heading', { name: 'I swam across the lake' })).toBeVisible();

    const { page } = await newMember('Tess');
    await page.goto(sam.page.url());
    // Counted as it is added, for it is gone again within two seconds.
    await page.evaluate(() => {
        new MutationObserver((changes) => {
            const added = changes.flatMap((change) => [...change.addedNodes]).filter((node) => node.nodeName === 'I').length;
            document.body.dataset.confetti = String(Number(document.body.dataset.confetti ?? 0) + added);
        }).observe(document.body, { childList: true });
    });
    const given = page.waitForResponse((response) => response.request().method() !== 'GET' && /reaction/.test(response.url()));
    await page.getByRole('button', { name: 'Add a reaction' }).first().click();
    await page.getByRole('dialog', { name: 'Reactions' }).getByRole('button', { name: 'Bravo' }).click();
    await given;
    await expect(page.getByRole('button', { name: 'Bravo 1' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('body')).toHaveAttribute('data-confetti', /^[1-9]/);

    await sam.page.reload();
    await expect(sam.page.getByRole('button', { name: 'Bravo 1' })).toHaveAttribute('aria-pressed', 'false');
});
