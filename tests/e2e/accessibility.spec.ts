import type { Page } from '@playwright/test';
import { deflateSync } from 'node:zlib';
import { expect, test } from './fixtures';

/** What each Tab stop of the page shows of itself: the share of nine points in it that nothing else covers. */
async function coveredStops(page: Page, presses: number): Promise<string[]> {
    const covered: string[] = [];
    for (let i = 0; i < presses; i++) {
        await page.keyboard.press('Tab');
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
                return { shown, name: el.getAttribute('aria-label') ?? el.textContent ?? '' };
            });
        const stop = await seen();
        if (stop === null) {
            break;
        }
        if (stop.shown === 0) {
            // A bar may still be on its way out of sight.
            await page.waitForTimeout(300);
            const settled = await seen();
            if (settled?.shown === 0) {
                covered.push(settled.name);
            }
        }
    }

    return covered;
}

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
        await expect(page).toHaveURL(/\/timeline$/);
        await expect(page.getByText(line)).toBeVisible();
    }

    await page.reload();
    expect(await coveredStops(page, 40)).toEqual([]);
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
