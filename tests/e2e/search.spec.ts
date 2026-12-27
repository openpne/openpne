import { expect, newGroup, test } from './fixtures';

test('talk and messages are found by those who can read them, and by nobody else', async ({ newMember }) => {
    const rosa = await newMember('Rosa');
    const sven = await newMember('Sven');
    const tilda = await newMember('Tilda');
    const group = newGroup('Mushroom pickers', rosa, sven);

    await sven.page.goto(`/groups/${group}/talk`);
    await sven.page.getByLabel('Message', { exact: true }).fill('Chanterelles by the old mill');
    await sven.page.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(sven.page.getByRole('listitem').filter({ hasText: 'Chanterelles by the old mill' })).toBeVisible();
    await sven.page.goto(`/messages/${rosa.id}`);
    await sven.page.getByLabel('Message', { exact: true }).fill('Keep the chanterelles a secret');
    await sven.page.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(sven.page.getByRole('listitem').filter({ hasText: 'Keep the chanterelles a secret' })).toBeVisible();

    await rosa.page.goto('/search/talk');
    await rosa.page.getByRole('searchbox').fill('chanterelles');
    await rosa.page.getByRole('searchbox').press('Enter');
    const found = rosa.page.getByRole('main').getByRole('link', { name: /chanterelles/i });
    await expect(found).toHaveCount(1);
    // The message itself, not only its room.
    await expect(found).toHaveAttribute('href', /[?&]m=\d+/);
    await expect(rosa.page.getByRole('main').getByRole('listitem').filter({ hasText: 'Mushroom pickers' })).toHaveCount(1);
    // The other tab keeps the word, and looks elsewhere.
    await rosa.page.getByRole('main').getByRole('link', { name: 'Messages', exact: true }).click();
    await expect(found).toContainText('a secret');
    await expect(found).toHaveCount(1);
    await found.click();
    await expect(rosa.page).toHaveURL(new RegExp(`/messages/${sven.id}\\b`));
    await expect(rosa.page.getByRole('listitem').filter({ hasText: 'Keep the chanterelles a secret' })).toBeVisible();

    await rosa.page.goto('/search/talk?keyword=chanterelles');
    await found.click();
    await expect(rosa.page).toHaveURL(new RegExp(`/groups/${group}/talk\\b`));
    await expect(rosa.page.getByRole('listitem').filter({ hasText: 'Chanterelles by the old mill' })).toBeVisible();

    for (const kind of ['talk', 'message']) {
        await tilda.page.goto(`/search/${kind}?keyword=chanterelles`);
        await expect(tilda.page.getByText(/^Nothing in .+ matched "chanterelles"\.$/)).toBeVisible();
        await expect(tilda.page.getByText('old mill').or(tilda.page.getByText('a secret'))).toHaveCount(0);
    }
});
