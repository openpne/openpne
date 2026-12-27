import { expect, newGroup, test } from './fixtures';

test('a room notifies of every message, of mentions only, or of nothing, as the member chose', async ({ newMember }) => {
    const uma = await newMember('Uma');
    const vito = await newMember('Vito');
    const talk = `/groups/${newGroup('Harbour swimmers', uma, vito)}/talk`;

    const choose = async (level: string) => {
        await uma.page.goto(talk);
        await uma.page.getByRole('button', { name: /^Notifications/ }).last().click();
        await uma.page.getByRole('menuitemradio', { name: level, exact: true }).click();
        await expect(uma.page.getByText('Settings updated.')).toBeVisible();
        // What the site kept, not what was pressed.
        await uma.page.reload();
        await expect(uma.page.getByRole('button', { name: `Notifications: ${level}` })).toBeVisible();
        // Away from the room, where what arrives would count as read.
        await uma.page.goto('/notifications');
    };
    const say = async (text: string, mentioning = false) => {
        const field = vito.page.getByLabel('Message', { exact: true });
        if (mentioning) {
            await field.pressSequentially('@Um');
            await vito.page.getByRole('option', { name: 'Uma' }).click();
        }
        await field.pressSequentially(text);
        await vito.page.getByRole('button', { name: 'Send', exact: true }).click();
        await expect(vito.page.getByRole('listitem').filter({ hasText: text })).toBeVisible();
        await uma.page.reload();
        await expect(uma.page.getByRole('heading', { name: 'Notifications' })).toBeVisible();
    };
    const told = (text: string) => uma.page.getByRole('main').getByRole('button').filter({ hasText: text });
    await vito.page.goto(talk);

    await choose('Every message');
    await say('The water is warm');
    await expect(told('The water is warm')).toBeVisible();

    await choose('Only mentions and replies');
    await say('Bring a towel');
    await expect(told('Bring a towel')).toHaveCount(0);
    await say('see you at six', true);
    await expect(told('see you at six')).toBeVisible();

    await choose('None');
    await say('or at seven', true);
    await expect(told('see you at six')).toBeVisible();
    await expect(told('or at seven')).toHaveCount(0);

    // The choice is Uma's alone.
    await vito.page.reload();
    await expect(vito.page.getByRole('button', { name: 'Notifications', exact: true })).toBeVisible();
});
