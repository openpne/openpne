import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';

const DIARY = 'input[name=diary_default_visibility]';

const checked = (page: Page) => page.locator(`${DIARY}:checked`).inputValue();
const focused = (page: Page) => page.evaluate(() => (document.activeElement as HTMLInputElement).value);

test('a setting saved as it is chosen is not saved by the arrow keys on the way', async ({ newMember }) => {
    const { page } = await newMember('Rin');
    await page.goto('/member/config');
    const saved: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/member/config/diary')) saved.push(request.postData() ?? '');
    });
    const before = await checked(page);
    const hint = page.locator('fieldset', { has: page.locator(DIARY) }).getByText('Press Space to choose.');

    await page.locator(`${DIARY}:checked`).focus();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(hint).toBeVisible();
    const chosen = await focused(page);
    expect(chosen).not.toBe(before);
    expect(await checked(page)).toBe(before);

    // One Tab leaves the group, and leaving is not a choice either.
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => (document.activeElement as HTMLInputElement).name)).not.toBe('diary_default_visibility');
    await expect(hint).toBeHidden();
    expect(await checked(page)).toBe(before);
    expect(saved).toEqual([]);

    await page.locator(`${DIARY}[value="${chosen}"]`).focus();
    await page.keyboard.press('Space');
    await expect(page.getByText('✓ Saved')).toBeVisible();
    expect(saved).toHaveLength(1);
    // The control was disabled while it saved, and the reader goes on from where they were.
    expect(await focused(page)).toBe(chosen);
    await page.reload();
    expect(await checked(page)).toBe(chosen);

    // One press of a pointer still saves.
    await page.locator('label', { has: page.locator(`${DIARY}[value="${before}"]`) }).click();
    await expect(page.getByText('✓ Saved')).toBeVisible();
    await page.reload();
    expect(await checked(page)).toBe(before);
});

test('the hint that goes as the focus leaves does not move the page under a click', async ({ newMember }) => {
    const { page } = await newMember('Rin');
    await page.goto('/member/config');
    const below = page.locator('label', { has: page.locator('input[name=appearance][value=dark]') });

    await page.locator(`${DIARY}:checked`).focus();
    const before = await below.boundingBox();
    await page.keyboard.press('ArrowDown');
    await expect(page.getByText('Press Space to choose.').filter({ visible: true })).toBeVisible();

    expect(await below.boundingBox()).toEqual(before);
});

test('a choice that could not be saved goes back to the one in force', async ({ newMember }) => {
    const { page } = await newMember('Rin');
    await page.goto('/member/config');
    const before = await checked(page);
    let answer = () => {};
    const held = new Promise<void>((resolve) => (answer = resolve));
    // Answered as Inertia answers a refused field, so that no failed request is reported.
    await page.route('**/member/config/diary', async (route) => {
        const current = await page.evaluate(async () => {
            const html = await (await fetch(location.href)).text();

            return JSON.parse(new DOMParser().parseFromString(html, 'text/html').querySelector('script[data-page]')?.textContent ?? 'null');
        });
        await held;
        await route.fulfill({
            headers: { 'x-inertia': 'true', 'content-type': 'application/json' },
            body: JSON.stringify({ ...current, props: { ...current.props, errors: { diary_default_visibility: 'Refused.' } } }),
        });
    });

    await page.locator(`${DIARY}:checked`).focus();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Space');
    await expect.poll(() => checked(page)).not.toBe(before);
    answer();

    await expect(page.getByText('Refused.')).toBeVisible();
    expect(await checked(page)).toBe(before);
});
