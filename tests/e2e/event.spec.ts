import { readFile } from 'node:fs/promises';
import { expect, newGroup, test } from './fixtures';

test('an event is given a start time, which its page and the calendar file carry, and a later one', async ({ newMember }) => {
    const { page, ...uma } = await newMember('Uma');
    const group = newGroup('Film club', uma);

    await page.goto(`/groups/${group}`);
    await page.getByRole('link', { name: 'Create an event' }).click();
    await page.getByLabel('Title').fill('An old comedy');
    await page.getByLabel('Open date').fill('2099-05-16');
    await page.getByLabel('Start time (optional)', { exact: true }).fill('19:30');
    await page.getByLabel('Area').fill('The small hall');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Bring a cushion.');
    await page.getByRole('button', { name: 'Post' }).click();
    await expect(page.getByRole('heading', { name: 'An old comedy' })).toBeVisible();
    await expect(page.getByRole('time').filter({ hasText: '19:30' })).toHaveAttribute('datetime', '2099-05-16T19:30');

    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Add to your own calendar app' }).click();
    // The site's clock is nine hours ahead of the one a calendar file is written in.
    expect(await readFile(await (await download).path(), 'utf8')).toContain('DTSTART:20990516T103000Z');

    await page.goto(`${page.url()}/edit`);
    await expect(page.getByLabel('Start time (optional)', { exact: true })).toHaveValue('19:30');
    await page.getByLabel('Start time (optional)', { exact: true }).fill('20:15');
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('time').filter({ hasText: '20:15' })).toHaveAttribute('datetime', '2099-05-16T20:15');
});
