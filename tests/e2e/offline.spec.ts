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

/** What the next refresh reads again, asked for as the page itself asks after its fifteen minutes. */
async function readAgain(page: Page): Promise<string[]> {
    // A change of the last two seconds is told twice (PageNumbers::tally).
    await page.waitForTimeout(3000);
    const asked: string[] = [];
    const note = (request: { url: () => string; headers: () => Record<string, string> }) => {
        const { pathname } = new URL(request.url());
        if (request.headers()['x-openpne-keep'] !== undefined) {
            asked.push(pathname);
        }
    };
    page.context().on('request', note);
    const outcome = await page.evaluate(async () => {
        const id = Number(JSON.parse(document.querySelector('script[data-page="app"]')!.textContent!).props.auth.user.id);
        const worker = (await navigator.serviceWorker.getRegistration())!.active!;
        const { port1, port2 } = new MessageChannel();
        const answered = new Promise<{ value?: { result: string } }>((resolve) => (port1.onmessage = ({ data }) => resolve(data)));
        worker.postMessage({ type: 'refresh', memberId: id, force: true }, [port2]);

        return (await answered).value?.result;
    });
    page.context().off('request', note);
    expect(outcome).toBe('kept');

    return asked;
}

test('a refresh asks one question when nothing is new, and otherwise reads only what changed', async ({ browser }) => {
    const { page, ...nora } = await onTheirPhone(browser, 'Nora');
    const { page: other, ...ivan } = await onTheirPhone(browser, 'Ivan');
    const group = newGroup('Allotment', nora, ivan);
    await other.goto('/diary/new');
    await other.getByLabel('Title').fill('Who took the spade');
    await other.getByRole('textbox', { name: 'Body' }).fill('I know who it was.');
    await other.getByRole('button', { name: 'Post', exact: true }).click();
    await other.waitForURL(/\/diary\/\d+$/);
    const diary = new URL(other.url()).pathname;
    await turnOn(page);
    expect(await keptPages(page)).toContain(`page:${diary}`);

    await readAgain(page);
    expect(await readAgain(page)).toEqual(['/offline/pages']);

    await other.goto(`/groups/${group}/talk`);
    await other.getByRole('textbox', { name: 'Message' }).fill('The beans are up');
    await other.getByRole('button', { name: 'Send' }).click();
    await expect(other.locator('li[data-talk-message-id]').filter({ hasText: 'The beans are up' })).toHaveCount(1);
    const afterTalk = await readAgain(page);
    expect(afterTalk).toContain('/offline/talk');
    expect(afterTalk).not.toContain(diary);
    expect(afterTalk).not.toContain('/diary/list');

    await other.goto(diary);
    await other.getByRole('main').getByRole('button', { name: 'More actions' }).first().click();
    await other.getByRole('menuitem', { name: 'Delete' }).click();
    await other.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
    await other.waitForURL((url) => url.pathname !== diary);
    const afterDeletion = await readAgain(page);
    expect(afterDeletion).toContain('/diary/list');
    expect(afterDeletion).not.toContain('/offline/talk');
    expect(await keptPages(page)).not.toContain(`page:${diary}`);

    await page.context().setOffline(true);
    await page.goto(`/groups/${group}/talk`);
    await expect(page.getByText('The beans are up')).toBeVisible();
    await page.goto('/diary/list');
    await expect(page.getByText('Who took the spade')).toHaveCount(0);
    await page.context().close();
    await other.context().close();
});
