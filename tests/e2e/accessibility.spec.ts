import type { Route } from '@playwright/test';
import { deflateSync } from 'node:zlib';
import { coveredStops } from './accessibility';
import { expect, newGroup, test } from './fixtures';

/** A black PNG. */
function picture(width: number, height: number): Buffer {
    const crcOf = (bytes: Buffer) => {
        let crc = ~0;
        for (const byte of bytes) {
            crc ^= byte;
            for (let bit = 0; bit < 8; bit++) {
                crc = crc & 1 ? (crc >>> 1) ^ 0xedb88320 : crc >>> 1;
            }
        }
        return ~crc >>> 0;
    };
    const chunk = (type: string, data: Buffer) => {
        const body = Buffer.concat([Buffer.from(type), data]);
        const out = Buffer.alloc(body.length + 8);
        out.writeUInt32BE(data.length, 0);
        body.copy(out, 4);
        out.writeUInt32BE(crcOf(body), body.length + 4);
        return out;
    };
    const header = Buffer.alloc(13);
    header.writeUInt32BE(width, 0);
    header.writeUInt32BE(height, 4);
    header[8] = 8;

    return Buffer.concat([
        Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
        chunk('IHDR', header),
        chunk('IDAT', deflateSync(Buffer.alloc((width + 1) * height))),
        chunk('IEND', Buffer.alloc(0)),
    ]);
}

test('nothing that floats over a phone screen hides what the keyboard stands on', async ({ newMember }) => {
    const { page } = await newMember('Uma');
    await page.setViewportSize({ width: 390, height: 520 });
    for (const line of ['First light', 'Low tide', 'Noon bells', 'Long shadows', 'Lamps lit']) {
        await page.goto('/timeline/new');
        await page.getByRole('textbox').first().fill(line);
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        // The first post of the whole run, to a site that has just started: a slow runner of CI takes its time over it.
        await expect(page).toHaveURL(/\/timeline$/, { timeout: 15_000 });
        await expect(page.getByText(line)).toBeVisible();
    }

    await page.reload();
    await expect(page.getByText('Lamps lit')).toBeVisible();
    expect(await coveredStops(page, 40)).toEqual([]);
});

test.describe('on a phone', () => {
    test.use({ contextOptions: { viewport: { width: 390, height: 520 }, isMobile: true, hasTouch: true } });

    test('a phone bar stays while the keyboard stands on it, and leaves under a finger', async ({ newMember }) => {
        const { page, ...reader } = await newMember('Wendy');
        const calendar = `/groups/${newGroup('Bar walkers', reader)}/calendar`;
        const bar = page.locator('nav[data-recedes]');
        const scrolledTo = () => page.evaluate(() => window.scrollY);

        await page.goto(calendar);
        await page.keyboard.press('Tab');
        for (const link of [bar.getByRole('link').first(), page.locator('header[data-recedes]').getByRole('link').first()]) {
            await link.focus();
            await page.keyboard.press('PageDown');
            await expect.poll(scrolledTo).toBeGreaterThan(100);
            // As long as a bar takes to go.
            await page.waitForTimeout(300);
            await expect(link).toBeFocused();
            await expect(link).toBeInViewport({ ratio: 1 });
            await page.keyboard.press('Home');
            await expect.poll(scrolledTo).toBe(0);
        }

        // The keyboard was on the tab before the finger, and the focus stays there from page to page.
        const tab = bar.locator('a[href="/notifications"]');
        await tab.focus();
        await tab.tap();
        await page.waitForURL('**/notifications');
        await page.goBack();
        await page.waitForURL(`**${calendar}`);
        await expect(tab).toBeFocused();
        await expect(bar).toBeInViewport();
        const touch = await page.context().newCDPSession(page);
        const finger = (type: 'touchStart' | 'touchMove', y: number) => touch.send('Input.dispatchTouchEvent', { type, touchPoints: [{ x: 375, y }] });
        // A read that ends just after a touch at the top counts as an arrival, and the bars stay for that swipe.
        await expect(async () => {
            await page.evaluate(() => window.scrollTo(0, 0));
            await finger('touchStart', 400);
            for (let y = 380; y >= 100; y -= 20) {
                await finger('touchMove', y);
            }
            await touch.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
            await expect(bar).not.toBeInViewport({ timeout: 1_000 });
        }).toPass({ timeout: 10_000 });
    });
});

test('a refused form takes the reader to the field to put right', async ({ newMember }) => {
    const { page } = await newMember('Vik');
    await page.setViewportSize({ width: 390, height: 520 });
    await page.goto('/groups/edit');
    await page.getByLabel('Name').evaluate((el) => el.removeAttribute('required'));
    await page.getByRole('button', { name: 'Create' }).click();

    await expect(page.getByLabel('Name')).toBeFocused();
    await expect(page.getByLabel('Name')).toBeInViewport();
});

test('a refused entry takes the writer to its title, and then to its body', async ({ newMember }) => {
    const { page } = await newMember('Yann');
    await page.setViewportSize({ width: 390, height: 520 });
    await page.goto('/diary/new');
    const title = page.getByLabel('Title');
    const body = page.getByRole('textbox', { name: 'Body' });
    await title.fill('Low tide');
    await body.pressSequentially('The boats lie on the sand.');

    // The form does not let either be sent, so the entry is spoilt on its way.
    for (const [part, spoilt, field] of [['title', ['not', 'text'], title], ['body', '', body]] as const) {
        const spoil = (route: Route) => route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON(), [part]: spoilt }) });
        await page.route('**/diary/create', spoil, { times: 1 });
        await page.getByRole('button', { name: 'Post', exact: true }).click();
        await expect(field).toHaveAttribute('aria-invalid', 'true');
        await expect(field).toBeFocused();
        await expect(field).toBeInViewport();
    }
});

test('the area of a picture is chosen by pressing arrows, without a drag', async ({ newMember }) => {
    const { page } = await newMember('Wren');
    // What is cut out of the picture, which has to be what the frame shows.
    await page.addInitScript(() => {
        const draw = CanvasRenderingContext2D.prototype.drawImage as (...args: unknown[]) => void;
        CanvasRenderingContext2D.prototype.drawImage = function (this: CanvasRenderingContext2D, ...args: unknown[]) {
            if (args.length === 9) {
                (window as unknown as { cutAt: number }).cutAt = args[1] as number;
            }
            draw.apply(this, args);
        } as typeof CanvasRenderingContext2D.prototype.drawImage;
    });
    const cutAt = () => page.evaluate(() => (window as unknown as { cutAt?: number }).cutAt);
    await page.goto('/member/avatar');
    const choose = () => page.locator('input[type=file]').last().setInputFiles({ name: 'wide.png', mimeType: 'image/png', buffer: picture(1600, 400) });
    await choose();
    const shown = page.getByRole('dialog').locator('img');
    await expect(shown).toBeVisible();
    const at = async () => (await shown.boundingBox())!.x;
    const resting = await at();

    await page.getByRole('button', { name: 'Move right' }).click();
    await expect.poll(at).toBeGreaterThan(resting + 10);
    await page.getByRole('button', { name: 'Move left' }).click();
    await expect.poll(at).toBeCloseTo(resting, 0);

    // One press, of a key and of a button, cuts the same area.
    const cuts: (number | undefined)[] = [];
    for (const press of [
        () => page.getByRole('group', { name: 'Picture area' }).press('ArrowRight'),
        () => page.getByRole('button', { name: 'Move right' }).click(),
    ]) {
        if (cuts.length > 0) {
            await choose();
        }
        await press();
        await page.getByRole('button', { name: 'Use this area' }).click();
        await expect(page.getByRole('dialog')).toBeHidden();
        cuts.push(await cutAt());
    }
    expect(cuts[0]).toBeGreaterThan(0);
    expect(cuts[1]).toBe(cuts[0]);
});
