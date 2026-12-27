import type { Page } from '@playwright/test';
import { createHmac } from 'node:crypto';
import path from 'node:path';
import { ROOT } from './site/env';
import { expect, seed, type SignIn, test } from './fixtures';

interface Step {
    does: 'Open' | 'Press' | 'Fill in' | 'Tick' | 'Untick' | 'Under';
    url: string | null;
    note: string;
    word: string | null;
    choice: string | null;
}

interface Walk {
    topic: string;
    look: 'modern' | 'classic';
    steps: Step[];
}

/** What a member would type there; the word alone says what is asked for. */
const TYPED: Record<string, (other: SignIn) => string> = {
    'Member ID': (other) => String(other.id),
    'New password': () => 'another-horse-battery-2',
    'New password (confirm)': () => 'another-horse-battery-2',
    Name: () => `Morning walks ${Date.now()}`,
};

/** What the member's authenticator app would show for the text under the QR code. */
async function codeOfTheApp(page: Page): Promise<string> {
    const secret = await page.locator('code').filter({ visible: true, hasText: /^[A-Z2-7]+$/ }).innerText();
    const bits = [...secret].map((letter) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(letter).toString(2).padStart(5, '0')).join('');
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
    const digest = createHmac('sha1', Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => parseInt(byte, 2)))).update(counter).digest();
    return String((digest.readUInt32BE(digest[19]! & 15) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}

const PICTURE = path.join(ROOT, 'public/images/NOTIFY_CENTER.png');

/** What says that it was done, where the page itself does. */
const DONE: Record<string, (page: Page) => Promise<void>> = {
    'profile-photo': async (page) => expect(page.getByRole('button', { name: 'Remove' }).first()).toBeVisible(),
    'two-factor': async (page) => expect(page.getByText('These codes are shown only this once.')).toBeVisible(),
    'diary-picture': async (page) => expect(page.locator('main img[src*="/img/"], #Body img[src*="/img/"]').first()).toBeVisible(),
    withdraw: async (page) => expect(page).toHaveURL(/\/login|\/$/),
    'diary-delete': async (page) => expect(page).not.toHaveURL(/\/diary\/\d+|deleteConfirm/),
    'group-create': async (page) => expect(page).toHaveURL(/\/groups\/\d+/),
    block: async (page) => expect(page.getByRole('button', { name: 'Unblock' }).or(page.getByRole('link', { name: 'Unblock' })).first()).toBeVisible(),
};

async function confirmWhoItIs(page: Page, member: SignIn): Promise<void> {
    const password = page.locator('#reauth_password, input[name=current_password]').filter({ visible: true }).first();
    await password.fill(member.password);
    await password.press('Enter');
    await expect(password).toBeHidden();
}

async function take(page: Page, step: Step, member: SignIn, other: SignIn, id: string): Promise<void> {
    const named = { name: step.word ?? '', exact: true };
    switch (step.does) {
        case 'Open':
            await page.goto((step.url ?? '').replace('{id}', id));
            return;
        case 'Press': {
            // While a question is open, what is behind it has no role.
            await page.getByRole('button', named).or(page.getByRole('link', named)).or(page.getByRole('menuitem', named)).filter({ visible: true }).first().click();
            if (step.note.includes('confirm it is them')) {
                await confirmWhoItIs(page, member);
            }
            return;
        }
        case 'Fill in':
            if (step.word === 'Authenticator app code') {
                // A box for each digit on Modern, one for all on Classic: typed as a person does, each digit leads to the next box.
                const code = await codeOfTheApp(page);
                await page.getByRole('group', named).getByRole('textbox').or(page.getByRole('textbox', named)).first().click();
                await page.keyboard.type(code);
                return;
            }
            await page.getByLabel(step.word ?? '', { exact: true }).or(page.getByRole('row', { name: step.word ?? '' }).getByRole('textbox')).filter({ visible: true }).first()
                .fill(TYPED[step.word ?? '']?.(other) ?? `new-${member.id}@example.com`);
            return;
        case 'Tick':
            await page.getByLabel(step.word ?? '', { exact: true }).check();
            return;
        case 'Untick': {
            const box = page.getByRole('checkbox', { name: step.word ?? '' }).and(page.locator(':checked')).filter({ visible: true }).first();
            const handle = await box.elementHandle();
            await handle?.click(); // One that is saved at once stays as it was until the answer is there.
            await expect(async () => expect(await handle?.isChecked()).toBe(false)).toPass({ timeout: 10_000 });
            return;
        }
        case 'Under': {
            const list = page.getByLabel(step.word ?? '', { exact: true });
            if (step.choice === null) {
                await list.and(page.locator('input[type=file]')).setInputFiles(PICTURE);
                return;
            }
            if (await list.first().evaluate((field) => field.tagName === 'SELECT').catch(() => false)) {
                await list.first().selectOption({ label: step.choice });
            } else {
                await page.getByRole('radio', { name: step.choice, exact: true }).first().check();
            }
        }
    }
}

const SIGNED_OUT = ['password-forgotten'];

for (const look of ['modern', 'classic'] as const) {
    test(`what an AI is told of the screens can be done there, on ${look}`, async ({ newMember, newVisitor }) => {
        test.setTimeout(240_000);
        const walks = seed<Walk[]>('how-to').filter((walk) => walk.look === look && walk.steps.length > 0);
        expect(walks.length).toBeGreaterThan(8);

        // Every topic is tried, so that one change of the screens is told whole.
        const failed: string[] = [];
        for (const { topic, steps } of walks) {
            if (look === 'classic' && SIGNED_OUT.includes(topic)) {
                continue; // A visitor who has not signed in has the look of the site.
            }
            const other = seed<SignIn>('member', 'Lee');
            const { page, ...member } = SIGNED_OUT.includes(topic) ? { ...seed<SignIn>('member', 'Kim'), page: await newVisitor() } : await newMember('Kim');
            if (look === 'classic') {
                // The skin of OpenPNE 3, kept byte for byte, names a list marker it never had.
                await page.route('**/opSkinBasicPlugin/css/skin/default/img/marker.gif', (route) => route.fulfill({ status: 204 }));
                await page.goto('/member/config');
                await page.getByRole('radio', { name: /^Classic/ }).check();
                await page.getByRole('button', { name: 'Switch' }).click();
                await expect(page.getByRole('button', { name: 'Logout' })).toBeVisible();
            }
            const id = topic.startsWith('diary-') ? String(seed<number>('diary', String(member.id))) : String(other.id);
            let at = '';
            try {
                for (const step of steps) {
                    at = `${step.does} ${step.word ?? step.url}`;
                    await take(page, step, member, other, id);
                }
                at = 'the end';
                await expect(page.getByRole('alert').filter({ hasText: /./ })).toHaveCount(0);
                await DONE[topic]?.(page);
            } catch (error) {
                failed.push(`${topic}, at “${at}” on ${page.url()}: ${(error as Error).message.split('\n')[0]}`);
            }
        }
        expect(failed, 'read-how-to tells members these').toEqual([]);
    });
}
