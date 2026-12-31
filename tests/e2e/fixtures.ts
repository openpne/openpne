import { test as base, expect, type Page } from '@playwright/test';
import { php } from './site/env';

export interface SignIn {
    id: number;
    name: string;
    email: string;
    password: string;
}

export function seed<T>(...args: string[]): T {
    return JSON.parse(php('tests/e2e/site/seed.php', ...args)) as T;
}

interface Fixtures {
    /** A page in a browser of its own, as one visitor's computer is. */
    newVisitor: () => Promise<Page>;
    /** A new member, signed in on a browser of their own. */
    newMember: (name: string) => Promise<SignIn & { page: Page }>;
    /** The same, for an administrator, with the admin panel open. */
    newAdministrator: (name: string) => Promise<SignIn & { page: Page }>;
}

export async function signIn(page: Page, member: Pick<SignIn, 'email' | 'password'>): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(member.email);
    await page.locator('#password').fill(member.password);
    await page.locator('form').filter({ has: page.locator('#password') }).locator('[type=submit]').click();
    await expect(page).not.toHaveURL(/\/login/);
}

const lossy = new WeakSet<Page>();

/** The site writes what the next form sent to $address holds, and its answer is lost on the way. */
export async function loseTheNextAnswer(page: Page, address: string): Promise<void> {
    lossy.add(page);
    await page.route(
        (url) => url.pathname === address,
        async (route) => {
            await route.fetch({ maxRedirects: 0 });
            await route.abort('connectionreset');
        },
        { times: 1 },
    );
}

/**
 * Whatever a test looks at, it also fails on what a member would not report: a script error, a
 * request that failed, a resource the content security policy refused.
 */
function watch(page: Page, faults: string[]): void {
    page.on('pageerror', (error) => {
        // An answer that a test itself loses (`loseTheNextAnswer`): Inertia raises it, and the page says so in its dialog.
        if (!lossy.has(page) || error.name !== 'HttpNetworkError') {
            faults.push(`${page.url()}: ${error.stack ?? error.message}`);
        }
    });
    page.on('response', (response) => {
        // Inertia's answers for a page outside it and for a place within a page (a `#`), which the client then opens.
        const elsewhere = response.status() === 409 && ['x-inertia-location', 'x-inertia-redirect'].some((header) => header in response.headers());
        if (response.status() >= 400 && !elsewhere) {
            faults.push(`${page.url()}: ${response.status()} from ${response.request().method()} ${response.url()}`);
        }
    });
    page.on('console', (message) => {
        // The script that Playwright's trace puts in every frame, refused by one that allows none (Chromium 161).
        if (message.text().startsWith("Blocked script execution in 'about:srcdoc'")) {
            return;
        }
        if (lossy.has(page) && message.text() === 'Failed to load resource: net::ERR_CONNECTION_RESET') {
            return;
        }
        // What the browser logs of a failed request is judged above, by its response.
        if (message.type() === 'error' && !message.text().startsWith('Failed to load resource: the server responded')) {
            faults.push(`${page.url()}: ${message.text()}`);
        }
    });
}

async function enter(kind: 'member' | 'admin', name: string, newVisitor: Fixtures['newVisitor']): Promise<SignIn & { page: Page }> {
    const member = seed<SignIn>(kind, name);
    const page = await newVisitor();
    await signIn(page, member);

    return { ...member, page };
}

/** The id of a new group that the first of these runs and the others have joined. */
export function newGroup(name: string, ...members: SignIn[]): number {
    return seed<number>('group', name, ...members.map((member) => String(member.id)));
}

export const test = base.extend<Fixtures>({
    newVisitor: async ({ browser, contextOptions }, provide) => {
        const faults: string[] = [];
        const contexts: Awaited<ReturnType<typeof browser.newContext>>[] = [];
        await provide(async () => {
            const context = await browser.newContext(contextOptions);
            contexts.push(context);
            const page = await context.newPage();
            watch(page, faults);
            return page;
        });
        await Promise.all(contexts.map((context) => context.close()));
        expect(faults, 'errors the browser reported').toEqual([]);
    },
    newMember: async ({ newVisitor }, provide) => {
        await provide((name) => enter('member', name, newVisitor));
    },
    newAdministrator: async ({ newVisitor }, provide) => {
        await provide(async (name) => {
            const administrator = await enter('admin', name, newVisitor);
            await administrator.page.goto('/admin');
            await administrator.page.getByLabel('Password').fill(administrator.password);
            await administrator.page.getByRole('button', { name: 'Confirm' }).click();
            await expect(administrator.page).toHaveURL(/\/admin$/);

            return administrator;
        });
    },
});

export { expect };
