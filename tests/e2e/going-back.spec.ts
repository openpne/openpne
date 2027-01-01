import type { Page } from '@playwright/test';
import { expect, seed, test } from './fixtures';

/** Android's Back, which Chromium hands to a CloseWatcher; from a keyboard only an Escape the page has not heard gets there. */
async function deviceBack(page: Page): Promise<void> {
    await page.evaluate(() => {
        window.addEventListener('keydown', (event) => event.isTrusted && event.key === 'Escape' && event.stopImmediatePropagation(), { capture: true, once: true });
    });
    await page.keyboard.press('Escape');
}

test('Back from an entry returns to the place in a list that was read on', async ({ newMember }) => {
    const { page, id } = await newMember('Hana');
    const writer = await newMember('Ken');
    seed('friends-diaries', String(id), String(writer.id), '25');
    await page.goto('/diary/listFriend');
    const entries = page.getByRole('main').getByRole('link', { name: 'A day out' });
    await expect(entries).toHaveCount(20);
    await page.getByRole('button', { name: 'Load more' }).click();
    await expect.poll(() => entries.count()).toBe(25);

    await entries.nth(23).scrollIntoViewIfNeeded();
    const place = await page.evaluate(() => window.scrollY);
    const address = String(await entries.nth(23).getAttribute('href'));
    await entries.nth(23).click();
    await expect(page).toHaveURL(new RegExp(`${address}$`));
    const read = page.waitForResponse((answer) => answer.url().endsWith('/diary/listFriend'));
    await page.goBack();
    await read;

    await expect(entries.nth(23)).toBeInViewport();
    expect(Math.abs((await page.evaluate(() => window.scrollY)) - place)).toBeLessThan(50);
});

for (const [when, toWrite, toRead] of [['before', 200, 400], ['after', 600, 50]] as const) {
    test(`Back pressed as soon as a list opens leads back, though the list notes its place ${when} the page returned to is shown`, async ({ newMember }) => {
        const { page, id } = await newMember(`Nao ${when}`);
        const friend = await newMember(`Rui ${when}`);
        // The accepted friend request is a row of the notifications.
        seed('friends-diaries', String(friend.id), String(id), '1');
        // As on a slow phone: what the list notes is encrypted only after Back.
        await page.addInitScript(([toWrite, toRead]) => {
            const { encrypt, decrypt } = SubtleCrypto.prototype;
            const after = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
            SubtleCrypto.prototype.encrypt = async function (...args) {
                await after(toWrite);

                return encrypt.apply(this, args);
            };
            SubtleCrypto.prototype.decrypt = async function (...args) {
                await after(toRead);

                return decrypt.apply(this, args);
            };
        }, [toWrite, toRead] as const);
        await page.goto('/timeline');
        await page.goto('/member/config');
        const before = page.url();
        await page.locator('a[href="/notifications"]:visible').first().click();
        await page.waitForURL('**/notifications');
        await expect(page.getByRole('main').getByRole('listitem').first()).toBeVisible();
        const read = page.waitForResponse((answer) => answer.url() === before);
        await page.goBack();
        await read;
        // Until the late write would have come.
        await page.waitForTimeout(700);

        await expect(page).toHaveURL(before);
        await expect(page.getByRole('heading', { level: 1, name: 'Settings' })).toBeVisible();
        // The entry itself was left alone too, and no other was put on top of it.
        await page.goBack();
        await expect(page).toHaveURL(/\/timeline$/);
    });
}

test('Back pressed twice leads two pages back, though the first one is still being read again', async ({ newMember }) => {
    const { page } = await newMember('Kai');
    // As on a slow phone: the second Back comes while the answer to the reread is being encrypted.
    await page.addInitScript(() => {
        const { encrypt } = SubtleCrypto.prototype;
        SubtleCrypto.prototype.encrypt = async function (...args) {
            await new Promise((resolve) => setTimeout(resolve, 300));

            return encrypt.apply(this, args);
        };
    });
    await page.goto('/member/config');
    const first = page.url();
    for (const place of ['/notifications', '/timeline']) {
        await page.locator(`a[href="${place}"]:visible`).first().click();
        await page.waitForURL(`**${place}`);
        await page.waitForTimeout(700);
    }
    const read = page.waitForResponse((answer) => answer.url().endsWith('/notifications'));
    await page.goBack();
    await read;
    await page.waitForTimeout(100);
    await page.goBack();
    await page.waitForTimeout(1000);

    await expect(page).toHaveURL(first);
    await expect(page.getByRole('heading', { level: 1, name: 'Settings' })).toBeVisible();
});

test('Back after signing out shows the sign-in page at its own address', async ({ newMember }) => {
    const { page } = await newMember('Ume');
    await page.goto('/member/config');
    await page.locator('a[href="/notifications"]:visible').first().click();
    await page.waitForURL('**/notifications');
    await page.getByRole('button', { name: 'Account menu' }).filter({ visible: true }).click();
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await page.waitForURL('**/login');
    await page.goBack();

    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('#password')).toBeVisible();
});

test('Back after an entry is posted, or deleted, does not lead to the empty form or the deleted entry', async ({ newMember }) => {
    const { page } = await newMember('Jun');
    await page.goto('/diary/list');
    await page.getByRole('link', { name: 'Write a diary' }).first().click();
    await page.getByLabel('Title').fill('Only once');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Written.');
    await page.getByRole('button', { name: 'Post' }).click();
    await expect(page).toHaveURL(/\/diary\/\d+$/);
    await page.goBack();
    await expect(page).toHaveURL(/\/diary\/list$/);

    await page.getByRole('main').getByRole('link', { name: 'Only once' }).click();
    await page.getByRole('main').getByRole('button', { name: 'More actions' }).click();
    await page.getByText('Delete', { exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect(page).toHaveURL(/\/diary\/listMember$/);
    await page.goBack();
    await expect(page).toHaveURL(/\/diary\/list$/);
    await expect(page.getByRole('alertdialog')).toBeHidden();
});

test("Android's Back closes what is open over the page, one at a time, and what is written stays", async ({ newMember }) => {
    const { page } = await newMember('Iris');
    await page.goto('/timeline');
    await page.locator('a[href="/timeline/new"]').filter({ visible: true }).first().click();
    await page.getByRole('main').getByRole('textbox').first().fill('Rain again on the hill.');
    await page.getByRole('main').getByRole('button', { name: 'Post' }).click();
    await expect(page).toHaveURL(/\/timeline$/);

    const row = page.getByRole('main').getByRole('listitem').filter({ hasText: 'Rain again on the hill.' });
    await row.hover();
    await row.getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    await deviceBack(page);
    await expect(page.getByRole('alertdialog')).toBeHidden();

    await page.getByRole('button', { name: 'Account menu' }).filter({ visible: true }).click();
    await expect(page.getByRole('menu')).toBeVisible();
    await deviceBack(page);
    await expect(page.getByRole('menu')).toBeHidden();

    await row.hover();
    await row.getByRole('button', { name: 'Edit' }).click();
    // A tooltip in it takes the first Escape for itself.
    await page.getByRole('dialog').getByRole('button', { name: 'Close' }).hover();
    await expect(page.getByRole('tooltip')).toBeVisible();
    await deviceBack(page);
    await expect(page.getByRole('dialog')).toBeHidden();

    await row.hover();
    await row.getByRole('button', { name: 'Edit' }).click();
    const text = page.getByRole('dialog').getByRole('textbox');
    await text.fill('Half a thought');
    // The browser tells several layers of one Back once a few have come with no touch between them.
    for (const time of ['once', 'twice', 'three times']) {
        await deviceBack(page);
        await expect(page.getByRole('alertdialog', { name: 'Leave this page?' }), time).toBeVisible();
        await deviceBack(page);
        await expect(page.getByRole('alertdialog')).toBeHidden();
        // Longer than the layer waits before it has the page ask.
        await page.waitForTimeout(200);
        await expect(page.getByRole('alertdialog')).toBeHidden();
        await expect(text).toHaveValue('Half a thought');
    }
    await expect(page).toHaveURL(/\/timeline$/);
});
