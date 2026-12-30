import { expect, test } from './fixtures';

test('the preview follows what is written, leads to its setting when pressed, and a save reaches a member', async ({ newAdministrator, newMember }) => {
    const { page } = await newAdministrator('Iris');
    // From another React screen, which takes the sidebar away with it.
    await page.goto('/admin/members');
    await page.getByRole('link', { name: 'Settings', exact: true }).click();
    await page.getByRole('link', { name: 'Site look settings' }).click();
    const preview = page.frameLocator('iframe');
    await expect(preview.locator('[data-look="logo"]').first()).toBeAttached();
    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/settings$/);
    await page.goForward();
    await expect(preview.locator('[data-look="logo"]').first()).toBeAttached();

    await page.getByRole('button', { name: 'Green' }).click();
    await expect(preview.locator('html')).toHaveCSS('--primary', '#16a34a');
    // Not saved: another test's page may be drawing the site icon in the stored color.
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(preview.locator('html')).not.toHaveCSS('--primary', '#16a34a');

    await page.getByRole('button', { name: 'Home', exact: true }).click();
    const notice = page.getByLabel('Home notice');
    await notice.fill('Closed on **Friday**');
    await expect(preview.locator('[data-look="notice"] strong')).toHaveText('Friday');

    // Nothing pressed in the preview works, except that it leads to its setting.
    await page.getByRole('button', { name: 'Login screen', exact: true }).click();
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    await preview.locator('[data-look="notice"]').click();
    await expect(notice).toBeFocused();
    await preview.getByRole('link', { name: 'Groups' }).first().click();
    await expect(preview.locator('[data-look="notice"]')).toBeVisible();

    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(notice).toHaveValue('');
    await page.getByRole('button', { name: 'Redo' }).click();
    await page.keyboard.press('Control+s');
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();

    const { page: home } = await newMember('Noa');
    await home.goto('/');
    await expect(home.getByText('Closed on Friday')).toBeVisible();

    // The other tests of this site find the settings as they were.
    await notice.fill('');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
});

test('the blocks of the home are moved with the keyboard and left out', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Uma');
    await page.goto('/admin/look');
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    const names = page.locator('form li > div > button:nth-of-type(2)');
    await expect(names.first()).toContainText('Birthdays today');

    const handle = page.getByRole('button', { name: 'Move Busy talks' });
    await handle.focus();
    for (let step = 0; step < 3; step++) {
        await page.keyboard.press('ArrowUp');
        await expect(handle).toBeFocused();
    }
    await expect(names.first()).toContainText('Busy talks');
    await page.getByRole('button', { name: 'Show Birthdays today' }).click();

    const saved = page.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/admin/look'));
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await saved;
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
    await page.reload();
    await page.getByRole('button', { name: 'Home', exact: true }).click();
    await expect(names.first()).toContainText('Busy talks');
    await expect(page.getByRole('button', { name: 'Show Birthdays today' })).toHaveAttribute('aria-pressed', 'false');

    // The other tests of this site find the home as it was.
    await page.getByRole('button', { name: 'Show Birthdays today' }).click();
    await handle.focus();
    for (let step = 0; step < 3; step++) {
        await page.keyboard.press('ArrowDown');
    }
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
});

test('the menu and the bottom bar of a phone are arranged, with a link of the site’s own', async ({ newAdministrator, newMember }) => {
    const { page } = await newAdministrator('Edda');
    await page.goto('/admin/look');
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
    const drawer = page.frameLocator('iframe').getByRole('dialog');
    await expect(drawer.getByRole('link', { name: 'Search' })).toBeVisible();

    await page.getByRole('button', { name: 'Show Search' }).click();
    await expect(drawer.getByRole('link', { name: 'Search' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Show Settings' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Add a link' }).click();
    await expect(page.getByLabel('Name', { exact: true })).toBeFocused();
    await page.getByLabel('Name', { exact: true }).fill('Find people');
    await page.getByLabel('Link URL').fill('/nowhere/at/all');
    await expect(drawer.getByText('Find people')).toBeVisible();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('This site has no page at /nowhere/at/all.')).toBeVisible();
    await page.getByLabel('Link URL').fill('/member/search');

    await page.getByRole('button', { name: 'Remove: Home' }).click();
    await page.getByRole('button', { name: 'Remove: Notifications' }).click();
    await page.getByLabel('Add to the bottom bar').selectOption({ label: 'Find people' });
    await expect(drawer).toHaveCount(0);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();

    const { page: phone } = await newMember('Pia');
    await phone.setViewportSize({ width: 390, height: 844 });
    await phone.goto('/');
    const bar = phone.getByRole('navigation', { name: 'Navigation' });
    await expect(bar.getByRole('link')).toHaveText(['Groups', 'Diaries', 'Find people']);
    await bar.getByRole('link', { name: 'Find people' }).click();
    await expect(phone).toHaveURL(/\/member\/search$/);
    await phone.getByRole('button', { name: 'Menu' }).click();
    await expect(phone.getByRole('dialog').getByRole('link', { name: 'Search', exact: true })).toHaveCount(0);

    // The other tests of this site find the menu as it was.
    await page.getByRole('button', { name: 'Find people', exact: true }).first().click();
    await page.getByRole('button', { name: 'Remove this link' }).click();
    await page.getByRole('button', { name: 'Back to the standard order' }).click();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Saved' })).toBeVisible();
});

test('a picture of any shape becomes the site icon, and a heavy logo is made lighter', async ({ newAdministrator }) => {
    const { page } = await newAdministrator('Ada');
    await page.goto('/admin/look');
    /** A PNG drawn in the page: a plain one, or noise that does not compress. */
    const picture = async (width: number, height: number, noise: boolean) => ({
        name: 'picture.png',
        mimeType: 'image/png',
        buffer: Buffer.from(
            await page.evaluate(
                async ([w, h, noisy]) => {
                    const canvas = document.createElement('canvas');
                    canvas.width = w;
                    canvas.height = h;
                    const context = canvas.getContext('2d')!;
                    const image = context.createImageData(w, h);
                    image.data.forEach((_, i) => (image.data[i] = i % 4 === 3 ? 255 : noisy ? Math.random() * 256 : 120));
                    context.putImageData(image, 0, 0);

                    return canvas.toDataURL('image/png').split(',')[1]!;
                },
                [width, height, noise] as const,
            ),
            'base64',
        ),
    });

    await page.getByRole('button', { name: 'Site icon', exact: true }).setInputFiles(await picture(900, 300, false));
    await page.getByRole('button', { name: 'Square logo', exact: true }).setInputFiles(await picture(1500, 1500, true));

    // Not saved: another test's page may be loading the logo as this one takes it away again.
    const chosen = (name: string) =>
        page
            .locator('label', { has: page.getByRole('button', { name, exact: true }) })
            .locator('img')
            .evaluate(async (image: HTMLImageElement) => {
                await image.decode();

                return { width: image.naturalWidth, height: image.naturalHeight, bytes: (await (await fetch(image.src)).blob()).size };
            });
    expect(await chosen('Site icon')).toMatchObject({ width: 512, height: 512 });
    await expect(page.getByText('This picture is small')).toBeHidden();
    expect((await chosen('Square logo')).bytes).toBeLessThan(1.5 * 1024 * 1024);

    await page.getByRole('button', { name: 'Undo' }).click();
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(page.getByRole('button', { name: 'Remove: Site icon' })).toBeHidden();
});
