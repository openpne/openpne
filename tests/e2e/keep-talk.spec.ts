import type { Page } from '@playwright/test';
import { expect, newGroup, test } from './fixtures';

const message = (page: Page, text: string) => page.locator('li[data-talk-message-id]').filter({ hasText: text });

async function say(page: Page, text: string): Promise<void> {
    await page.getByRole('textbox', { name: 'Message' }).fill(text);
    await page.getByRole('button', { name: 'Send' }).click();
    await expect(message(page, text)).toBeVisible();
}

test('what was said in talk is kept as a topic, and only one\'s own words as a diary', async ({ newMember }) => {
    const { page, ...iris } = await newMember('Iris');
    const { page: theirs, ...hugo } = await newMember('Hugo');
    const group = newGroup('Winter trip', iris, hugo);

    await theirs.goto(`/groups/${group}/talk`);
    await say(theirs, 'Shall we stay at the lake?');
    await page.goto(`/groups/${group}/talk`);
    await say(page, 'Yes, I booked two *rooms*');
    await say(page, 'Bring warm socks');

    // From the form of a new topic, as one who looks for it there.
    await page.goto(`/groups/${group}/topics/new`);
    await page.getByRole('link', { name: 'Choose from the talk' }).click();
    const bar = page.getByRole('group', { name: 'Choose messages to keep' });
    await message(page, 'Shall we stay').click();
    await expect(bar.getByRole('button', { name: 'Make a diary' })).toBeDisabled();
    await message(page, 'Bring warm socks').click();
    await bar.getByRole('button', { name: 'Choose those between too' }).click();
    await expect(bar.getByText('3 messages chosen')).toBeVisible();
    await bar.getByRole('button', { name: 'Make a topic' }).click();
    await page.waitForURL(/\/topics\/new/);
    await page.getByLabel('Title').fill('The trip');
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    await page.waitForURL(/\/topics\/\d+$/);
    await expect(page.getByText('Shall we stay at the lake?')).toBeVisible();
    await expect(page.getByText('Yes, I booked two *rooms*')).toBeVisible();

    // Nobody reloads the other member's screen, which asks every 8 seconds.
    const named = message(theirs, 'Bring warm socks').getByRole('link', { name: /The trip/ });
    await expect(named).toBeVisible({ timeout: 15_000 });
    await named.click();
    await expect(theirs.getByRole('heading', { name: 'The trip' })).toBeVisible();

    await page.goto(`/groups/${group}/talk?keep=1`);
    await message(page, 'Shall we stay').click();
    await message(page, 'Yes, I booked').click();
    await expect(bar.getByText('Only your own messages go into a diary.')).toBeVisible();
    await bar.getByRole('button', { name: 'Make a diary' }).click();
    await page.waitForURL(/\/diary\/new/);
    await page.getByLabel('Title').fill('Packing');
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    await page.waitForURL(/\/diary\/\d+$/);
    await expect(page.getByText('Yes, I booked two *rooms*')).toBeVisible();
    await expect(page.getByText('Shall we stay')).toBeHidden();
});
