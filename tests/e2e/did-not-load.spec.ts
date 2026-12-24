import { expect, test as base } from '@playwright/test';

// Not the fixtures' page: that one fails on the very errors this is about.
base('a page whose scripts could not be fetched says so, and its link loads it again', async ({ page }) => {
    const refused: string[] = [];
    page.on('console', (message) => message.text().includes('Content Security Policy') && refused.push(message.text()));
    // Every script tag of the page fails with it.
    await page.route('**/build/assets/*.js', (route) => route.abort());
    await page.goto('/login');
    await expect(page.locator('#did-not-load')).toBeVisible();

    await page.unroute('**/build/assets/*.js');
    let loads = 0;
    page.on('request', (request) => request.isNavigationRequest() && loads++);
    await page.locator('#did-not-load a').click();

    await expect(page.locator('#email')).toBeVisible();
    await expect(page.locator('#did-not-load')).toBeHidden();
    expect(loads).toBe(1);
    expect(refused).toEqual([]);
});
