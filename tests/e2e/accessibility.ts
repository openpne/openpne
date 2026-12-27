import { expect, type Page } from '@playwright/test';
import type { AxeResults, RunOptions } from 'axe-core';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const axe = readFileSync(fileURLToPath(import.meta.resolve('axe-core')), 'utf8');

/** The rules of axe-core that stand for a criterion of WCAG 2.2, levels A and AA. */
const EVERY_RULE: RunOptions = {
    runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'],
    // It takes the initials drawn in an avatar for words that the member's name would have to hold.
    rules: { 'label-content-name-mismatch': { enabled: false } },
    resultTypes: ['violations'],
};
const COLOURS: RunOptions = { runOnly: { type: 'rule', values: ['color-contrast'] }, resultTypes: ['violations'] };

/** Puts the page in the colours of a light or a dark system, and waits for the last of them. */
async function wear(page: Page, colorScheme: 'light' | 'dark'): Promise<void> {
    await page.emulateMedia({ colorScheme });
    await page.waitForFunction((dark) => document.documentElement.classList.contains('dark') === dark, colorScheme === 'dark');
    await page.evaluate(async () => {
        const frame = () => new Promise((done) => requestAnimationFrame(done));
        await frame();
        await frame();
        // A colour on its way to another is judged as neither.
        document.getAnimations().filter((animation) => animation instanceof CSSTransition).forEach((transition) => transition.finish());
    });
}

async function violations(page: Page, options: RunOptions): Promise<string[]> {
    const { violations } = await page.evaluate((options) => (window as unknown as { axe: { run: (of: Document, options: RunOptions) => Promise<AxeResults> } }).axe.run(document, options), options);

    return violations.flatMap(({ id, help, nodes }) => nodes.map(({ target, failureSummary }) => `${id} (${help}) at ${target.join(' ')}: ${failureSummary?.split('\n').slice(1).join(' ').trim()}`));
}

/**
 * What axe-core finds wrong with the page as it stands, and with `inTheDark` again in its dark colours. It finds only what
 * a program can: a name that is there and says the wrong thing passes.
 */
export async function inaccessible(page: Page, { inTheDark = false } = {}): Promise<string[]> {
    // Read by the browser's own debugger, which the page's content security policy does not bind.
    if (!(await page.evaluate(() => 'axe' in window))) {
        await page.evaluate(axe);
    }
    // Tall enough for the bars that stay put to lie over nothing: what is half under one is judged by the half.
    const size = page.viewportSize()!;
    await page.setViewportSize({ width: size.width, height: 5000 });
    await wear(page, 'light');
    const light = await violations(page, EVERY_RULE);
    let dark: string[] = [];
    if (inTheDark) {
        await wear(page, 'dark');
        dark = await violations(page, COLOURS);
    }
    await page.setViewportSize(size);

    return [...light, ...dark.map((fault) => `in the dark, ${fault}`)];
}

/** The Tab stops of which nothing shows: of nine points in each, something else covers every one. A walk that comes to no stop in the page's main part is a fault of its own. */
export async function coveredStops(page: Page, presses: number, key: 'Tab' | 'Shift+Tab' = 'Tab'): Promise<string[]> {
    const covered: string[] = [];
    let reached = false;
    for (let i = 0; i < presses; i++) {
        await page.keyboard.press(key);
        const seen = () =>
            page.evaluate(() => {
                const el = document.activeElement;
                if (el === null || el === document.body) {
                    return null;
                }
                const box = el.getBoundingClientRect();
                const points = [0.2, 0.5, 0.8].flatMap((x) => [0.2, 0.5, 0.8].map((y) => [box.x + box.width * x, box.y + box.height * y] as const));
                const shown = points.filter(([x, y]) => {
                    const top = document.elementFromPoint(x, y);
                    return top !== null && (el.contains(top) || top.contains(el));
                }).length;
                return { shown, inMain: el.closest('main') !== null, name: el.getAttribute('aria-label') ?? el.textContent ?? '' };
            });
        const stop = await seen();
        if (stop === null) {
            break;
        }
        reached ||= stop.inMain;
        if (stop.shown === 0) {
            // A bar may still be on its way out of sight.
            await page.waitForTimeout(300);
            const settled = await seen();
            if (settled?.shown === 0) {
                covered.push(settled.name);
            }
        }
    }

    return reached ? covered : ['nothing in the main part of the page takes the focus', ...covered];
}

/**
 * Puts the focus on the last thing on the page that takes it, to walk back from. A phone's bottom bar goes as the page is
 * scrolled down and drops the focus it holds, so one that was still on its way out is tried past.
 */
export async function goToTheEnd(page: Page): Promise<void> {
    await expect(async () => {
        const last = await page.evaluateHandle(() => {
            const stops = [...document.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [contenteditable=true]')];
            const end = stops.filter((stop) => stop.checkVisibility() && !stop.matches(':disabled') && !stop.closest('[inert]')).at(-1);
            end?.focus();

            return end;
        });
        await page.waitForTimeout(300);
        expect(await last.evaluate((end) => end !== undefined && end === document.activeElement)).toBe(true);
    }).toPass({ timeout: 5_000 });
}
