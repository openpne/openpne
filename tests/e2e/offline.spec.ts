import type { Browser, Page } from '@playwright/test';
import { expect, newGroup, seed, signIn, test, type SignIn } from './fixtures';

/** Not by `newMember`, which counts each request without a connection as a fault. */
async function onTheirPhone(browser: Browser, name: string, kind: 'member' | 'admin' = 'member'): Promise<SignIn & { page: Page }> {
    const member = seed<SignIn>(kind, name);
    const page = await (await browser.newContext()).newPage();
    await signIn(page, member);

    return { ...member, page };
}

const keptPages = (page: Page) =>
    page.evaluate(async () => {
        if (!(await indexedDB.databases()).some(({ name }) => name === 'openpne-offline')) {
            return [];
        }
        const database = await new Promise<IDBDatabase>((resolve) => {
            const request = indexedDB.open('openpne-offline');
            request.onsuccess = () => resolve(request.result);
        });
        const keys = await new Promise<IDBValidKey[]>((resolve) => {
            const request = database.transaction('kept').objectStore('kept').getAllKeys();
            request.onsuccess = () => resolve(request.result);
        });
        database.close();

        return keys.map(String);
    });

async function turnOn(page: Page): Promise<void> {
    await page.goto('/member/config');
    await page.getByText('Use on this device').click();
    await expect(page.getByText(/On this device, as of/)).toBeVisible({ timeout: 30_000 });
}

test('the site opens without a connection, and what was written in talk is sent once there is one', async ({ browser }) => {
    const { page, ...mina } = await onTheirPhone(browser, 'Mina');
    const group = newGroup('Night walk', mina);
    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Lights at the harbour');
    await page.getByRole('textbox', { name: 'Body' }).fill('We counted nine ships.');
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    await page.waitForURL(/\/diary\/\d+$/);
    const diary = new URL(page.url()).pathname;
    await turnOn(page);

    await page.context().setOffline(true);
    // As a phone opens it anew: from its own address, not from a page already open.
    await page.goto('/');
    await expect(page.getByText(/You see what this device had at/)).toBeVisible();
    await page.goto(diary);
    await expect(page.getByText('We counted nine ships.')).toBeVisible();
    await page.goto('/member/config');
    await expect(page.getByText('This page is not on this device')).toBeVisible();
    await page.goto(`/groups/${group}/talk`);
    await page.getByRole('textbox', { name: 'Message' }).fill('I am in the tunnel');
    await page.getByRole('button', { name: 'Send' }).click();
    await expect(page.locator('[data-waiting-message]').filter({ hasText: 'I am in the tunnel' })).toBeVisible();

    await page.context().setOffline(false);
    const sent = page.locator('li[data-talk-message-id]').filter({ hasText: 'I am in the tunnel' });
    await expect(sent).toHaveCount(1, { timeout: 20_000 });
    await expect(page.locator('[data-waiting-message]')).toHaveCount(0);
    await page.reload();
    await expect(sent).toHaveCount(1);
    await page.context().close();
});

test('what the member deletes leaves the device at once, and signing out empties it', async ({ browser }) => {
    const { page } = await onTheirPhone(browser, 'Otto');
    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Said too much');
    await page.getByRole('textbox', { name: 'Body' }).fill('It was me.');
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    await page.waitForURL(/\/diary\/\d+$/);
    const diary = new URL(page.url()).pathname;
    await turnOn(page);
    expect(await keptPages(page)).toContain(`page:${diary}`);

    await page.goto(diary);
    await page.getByRole('main').getByRole('button', { name: 'More actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await expect.poll(() => keptPages(page), { timeout: 20_000 }).not.toContain(`page:${diary}`);

    await page.context().setOffline(true);
    await page.goto('/');
    await page.getByRole('button', { name: 'Otto' }).click();
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await expect.poll(() => keptPages(page).catch(() => ['unknown'])).toEqual([]);
    await page.context().close();
});

test('the next member on a browser finds nothing of the one before, and the setting and the admin panel stay as they are', async ({ browser }) => {
    const { page } = await onTheirPhone(browser, 'Rosa', 'admin');
    await turnOn(page);
    await page.reload();
    await expect(page.getByRole('radio', { name: 'Use on this device' })).toBeChecked();
    // It lets in only a page being opened, which a request of the worker's own does not say it is.
    await page.goto('/admin');
    await expect(page.getByLabel('Password')).toBeVisible();

    // Their login ended without their signing out.
    await page.context().clearCookies();
    const next = seed<SignIn>('member', 'Theo');
    await signIn(page, next);
    await expect.poll(() => keptPages(page)).toEqual([]);
    await page.context().close();
});
