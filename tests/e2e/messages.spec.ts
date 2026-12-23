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
