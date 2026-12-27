import { expect, test } from './fixtures';

test('a direct message is sent and answered, and the answer arrives without a reload', async ({ newMember }) => {
    const ida = await newMember('Ida');
    const jun = await newMember('Jun');

    await ida.page.goto(`/member/${jun.id}`);
    await ida.page.getByRole('link', { name: 'Send a message' }).click();
    await ida.page.getByLabel('Message', { exact: true }).fill('Lunch on Friday?');
    await ida.page.getByRole('button', { name: 'Send' }).click();
    await expect(ida.page.getByRole('listitem').filter({ hasText: 'Lunch on Friday?' })).toBeVisible();

    await jun.page.goto('/messages');
    await jun.page.getByRole('link', { name: /Ida/ }).click();
    await expect(jun.page.getByRole('listitem').filter({ hasText: 'Lunch on Friday?' })).toBeVisible();
    await jun.page.getByLabel('Message', { exact: true }).fill('Gladly.');
    await jun.page.getByRole('button', { name: 'Send' }).click();
    await expect(ida.page.getByRole('listitem').filter({ hasText: 'Gladly.' })).toBeVisible({ timeout: 30_000 });
});

test('a reader on their way up a conversation is not taken back as the unread counts come in, and Back finds their place', async ({ newMember }) => {
    const { page } = await newMember('Rosa');
    const other = await newMember('Theo');
    const path = `/messages/${other.id}`;
    await page.goto(path);
    await page.getByLabel('Message', { exact: true }).fill('a long tale\n'.repeat(120));
    await page.getByRole('button', { name: 'Send' }).click();
    await expect(page.getByRole('listitem').filter({ hasText: 'a long tale' })).toBeVisible();
    // Opened anew, for the page to come with the message.
    await page.goto('/groups');
    await page.goto(path);

    const top = () => page.evaluate(() => document.querySelector('[data-page-box]')?.scrollTop ?? 0);
    // Inertia keeps a place once it has been still for a tenth of a second.
    await page.waitForTimeout(400);
    const foot = await top();
    // Late, so that the reader is well on their way.
    await page.route('**/unread-counts', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 700));
        await route.continue();
    });
    const counted = page.waitForResponse('**/unread-counts');
    const moved = page.evaluate(async () => {
        const box = document.querySelector('[data-page-box]')!;
        let moved = 0;
        document.dispatchEvent(new Event('visibilitychange'));
        for (const until = performance.now() + 1500; performance.now() < until; moved += 5) {
            box.scrollBy({ top: -5 });
            await new Promise(requestAnimationFrame);
        }

        return moved;
    });
    await counted;
    const place = Math.max(foot - (await moved), 0);
    expect(Math.abs((await top()) - place)).toBeLessThanOrEqual(1);

    // As above.
    await page.waitForTimeout(400);
    await page.getByRole('link', { name: 'Groups', exact: true }).first().click();
    await expect(page.getByRole('heading', { level: 1, name: 'Groups' })).toBeVisible();
    await page.goBack();
    await expect.poll(async () => Math.abs((await top()) - place)).toBeLessThanOrEqual(1);
    await page.waitForTimeout(400);
    await page.reload();
    await expect.poll(async () => Math.abs((await top()) - place)).toBeLessThanOrEqual(1);
});
