import path from 'node:path';
import { expect, newGroup, test } from './fixtures';
import { ROOT } from './site/env';

test('words, and a picture the group registered, are sent to its talk as stickers', async ({ newMember }) => {
    const { page, ...pia } = await newMember('Pia');
    const quin = await newMember('Quin');
    const group = newGroup('Morning runners', pia, quin);

    await page.goto(`/groups/${group}/stickers`);
    await page.getByLabel('Image').setInputFiles(path.join(ROOT, 'public/images/no_image.gif'));
    await page.getByLabel('Name').fill('Well run');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await expect(page.getByLabel('Members can choose it')).toBeChecked();

    await quin.page.goto(`/groups/${group}/talk`);
    await quin.page.getByLabel('Message', { exact: true }).fill('Hooray');
    const stickers = quin.page.getByRole('button', { name: 'Stickers' });
    await stickers.click();
    const panel = quin.page.getByRole('group', { name: 'Stickers', exact: true });
    const neon = panel.getByRole('button', { name: 'Send "Hooray" as a sticker: Neon' });
    const drawn = await neon.locator('svg').innerHTML();
    await neon.click();
    await expect(quin.page.getByLabel('Message', { exact: true })).toHaveValue('');
    // It closes once the sticker is sent.
    await expect(panel).toBeHidden();
    await stickers.click();
    await panel.getByRole('button', { name: 'Group', exact: true }).click();
    await panel.getByRole('button', { name: 'Send the sticker "Well run"' }).click();
    await expect(panel).toBeHidden();

    await page.goto(`/groups/${group}/talk`);
    const talk = page.getByRole('listitem');
    const words = talk.getByRole('img', { name: 'Hooray' });
    await expect(words.getByText('Hooray').last()).toBeVisible();
    expect(await words.innerHTML()).toBe(drawn);
    // The name alone would stand there for a picture that could not be read.
    await expect.poll(() => talk.getByRole('img', { name: 'Well run' }).evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
});
