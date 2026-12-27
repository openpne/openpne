import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';

/** A photo too heavy for the site, which the browser writes again before the upload. */
async function heavyPhoto(page: Page): Promise<{ name: string; mimeType: string; buffer: Buffer }> {
    const data = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.width = 640;
        canvas.height = 480;
        const drawing = canvas.getContext('2d')!;
        drawing.fillStyle = 'rgb(200, 30, 30)';
        drawing.fillRect(0, 0, 640, 480);
        return canvas.toDataURL('image/jpeg').split(',')[1]!;
    });

    // What follows a JPEG's end is not part of the picture.
    return { name: 'harbour.jpg', mimeType: 'image/jpeg', buffer: Buffer.concat([Buffer.from(data, 'base64'), Buffer.alloc(6 * 1024 * 1024)]) };
}

/** The entry's photo is the one picked, not an empty frame of its size. */
async function expectThePhoto(page: Page): Promise<void> {
    const image = page.getByRole('button', { name: 'Image 1' }).locator('img');
    await expect(image).toBeVisible();
    const [red, green, blue] = await image.evaluate(async (shown: HTMLImageElement) => {
        await shown.decode();
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const drawing = canvas.getContext('2d')!;
        drawing.drawImage(shown, 0, 0, 1, 1);
        return Array.from(drawing.getImageData(0, 0, 1, 1).data);
    });
    expect(red, 'red in the photo').toBeGreaterThan(150);
    expect(Math.max(green!, blue!), 'other colours in the photo').toBeLessThan(90);
}

test('an entry posted before its photo is shrunk goes once, with the shrunk photo', async ({ newMember }) => {
    const { page } = await newMember('Yara');
    // The decoding, which the shrink begins with, waits until it is let go.
    await page.addInitScript(() => {
        const decode = window.createImageBitmap.bind(window);
        const gate = new Promise<void>((open) => Object.assign(window, { finishShrinking: open }));
        window.createImageBitmap = async (...args: unknown[]) => {
            await gate;
            return (decode as (...args: unknown[]) => Promise<ImageBitmap>)(...args);
        };
    });
    let sent = 0;
    page.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/diary/create') {
            sent++;
        }
    });

    await page.goto('/diary/new');
    await page.getByLabel('Attachments').setInputFiles(await heavyPhoto(page));
    await expect(page.getByText('Processing attachments…')).toBeVisible();
    // Written after the pick, which must not put the photo as picked back.
    await page.getByLabel('Title').fill('Boats at dusk');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Seven of them.');
    const post = page.getByRole('button', { name: 'Post' });
    await post.click();
    await post.click();
    await expect(page.getByText('Processing attachments…')).toBeVisible();
    expect(sent, 'posts made during the shrink').toBe(0);

    await page.evaluate(() => (window as unknown as { finishShrinking: () => void }).finishShrinking());
    await expect(page.getByRole('heading', { name: 'Boats at dusk' })).toBeVisible();
    await expect(page.getByText('Seven of them.')).toBeVisible();
    await expectThePhoto(page);
    expect(sent, 'posts made for two presses').toBe(1);
});

test.describe('on a phone', () => {
    test.use({ contextOptions: { viewport: { width: 390, height: 560 }, isMobile: true, hasTouch: true } });

    test('the body editor formats, takes a file from its own button and puts the keyboard away', async ({ newMember }) => {
        const { page } = await newMember('Zoe');
        await page.goto('/diary/new');
        const body = page.getByRole('textbox', { name: 'Body' });
        const toolbar = page.getByRole('toolbar', { name: 'Formatting' });
        const hide = toolbar.getByRole('button', { name: 'Hide the keyboard' });
        await expect(toolbar).toBeVisible();
        await expect(hide).toBeHidden();
        await body.tap();
        await body.pressSequentially('Low tide, ');
        await toolbar.getByRole('button', { name: 'Bold' }).tap();
        await body.pressSequentially('mind the rocks');

        // Below the fold until a file is picked. The tap on the body may have scrolled the page to reach it.
        await page.evaluate(() => window.scrollTo(0, 0));
        await expect(page.getByLabel('Attachments')).not.toBeInViewport();
        const picking = page.waitForEvent('filechooser');
        await toolbar.getByRole('button', { name: 'Attach a file' }).tap();
        await (await picking).setFiles({ ...(await heavyPhoto(page)), name: 'tide.jpg' });
        await expect(page.getByRole('button', { name: 'Remove tide.jpg' })).toBeInViewport();
        await hide.tap();
        await expect(body).not.toBeFocused();
        await expect(hide).toBeHidden();

        await page.getByRole('button', { name: 'Post' }).tap();
        await expect(page).toHaveURL(/\/diary\/\d+$/);
        await expect(page.getByRole('main').getByRole('paragraph').filter({ hasText: 'Low tide, mind the rocks' })).toBeVisible();
        await expect(page.locator('strong').filter({ hasText: 'mind the rocks' })).toHaveText('mind the rocks');
        await expectThePhoto(page);
    });
});

test("the device's own way of closing closes an open photo, not the page", async ({ newMember }) => {
    const { page } = await newMember('Pia');

    await page.goto('/timeline/new');
    await page.getByLabel('Body').fill('The harbour at noon.');
    await page.getByLabel('Attachment', { exact: true }).setInputFiles(await heavyPhoto(page));
    await page.getByRole('button', { name: 'Post', exact: true }).click();
    const photo = page.getByRole('button', { name: 'Image 1' });
    await photo.click();
    await expect(page.getByRole('dialog', { name: 'Image' })).toBeVisible();
    const address = page.url();

    // Android's Back arrives this way. Here the key does, once no script of the page can hear it.
    await page.evaluate(() => window.addEventListener('keydown', (event) => event.stopImmediatePropagation(), true));
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog', { name: 'Image' })).toBeHidden();
    await expect(photo).toBeFocused();
    expect(page.url()).toBe(address);
});
