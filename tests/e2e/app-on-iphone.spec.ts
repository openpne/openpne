import { expect, test } from './fixtures';

/** Runs in the page, before its scripts: the app on an iPhone's Home Screen, its share sheet a list of what it was given. */
function asAppOnIphone(): void {
    Object.defineProperties(navigator, {
        standalone: { value: true },
        userAgent: { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148' },
        canShare: { value: () => true },
        share: {
            value: async ({ files }: { files: File[] }) => {
                const texts = await Promise.all(files.map(async (file) => `${file.name}: ${await file.text()}`));
                document.documentElement.dataset.shared = texts.join();
            },
        },
    });
}

test('in the app on an iPhone an attachment goes to the share sheet, with the page still there', async ({ newMember }) => {
    const { page } = await newMember('Ines');
    await page.addInitScript(asAppOnIphone);

    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Minutes');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Attached.');
    await page.locator('input[type=file]').first().setInputFiles({ name: '議事録.txt', mimeType: 'text/plain', buffer: Buffer.from('all agreed') });
    await page.getByRole('button', { name: 'Post' }).click();

    await page.getByRole('link', { name: /議事録\.txt/ }).click();
    await expect(page.locator('html')).toHaveAttribute('data-shared', '議事録.txt: all agreed');
    await expect(page.getByRole('heading', { name: 'Minutes' })).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});
