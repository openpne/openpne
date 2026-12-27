import { expect, test } from './fixtures';

test('a diary entry is written, commented on, and the comment reaches its author', async ({ newMember }) => {
    const ann = await newMember('Ann');
    const ben = await newMember('Ben');

    await ann.page.goto('/diary/new');
    await ann.page.getByLabel('Title').fill('A walk along the river');
    await ann.page.getByRole('textbox', { name: 'Body' }).pressSequentially('The herons are back.');
    await ann.page.getByRole('button', { name: 'Post' }).click();
    await expect(ann.page.getByRole('heading', { name: 'A walk along the river' })).toBeVisible();
    await expect(ann.page.getByText('The herons are back.')).toBeVisible();

    await ben.page.goto('/diary/list');
    await ben.page.getByRole('link', { name: 'A walk along the river' }).click();
    await ben.page.getByLabel('Comment').fill('How many did you see?');
    await ben.page.getByRole('button', { name: 'Post comment' }).click();
    await expect(ben.page.getByRole('listitem').filter({ hasText: 'How many did you see?' })).toBeInViewport();

    await ann.page.goto('/notifications');
    await ann.page.getByRole('button', { name: /Ben commented on your diary/ }).click();
    await expect(ann.page.getByRole('listitem').filter({ hasText: 'How many did you see?' })).toBeInViewport();
    await expect(ann.page).toHaveURL(/#comment-\d+$/);
});

test('leaving an unfinished entry asks first, and staying keeps what was written', async ({ newMember }) => {
    const { page } = await newMember('Cleo');

    await page.goto('/diary/new');
    await page.getByLabel('Title').fill('Half a thought');
    await page.getByRole('link', { name: 'Timeline' }).click();
    const question = page.getByRole('alertdialog', { name: 'Leave this page?' });
    await question.getByRole('button', { name: 'Keep writing' }).click();
    await expect(page.getByLabel('Title')).toHaveValue('Half a thought');

    await page.getByRole('link', { name: 'Timeline' }).click();
    await question.getByRole('button', { name: 'Leave' }).click();
    await expect(page).toHaveURL(/\/timeline$/);
});

test('an entry for friends opens once the two are friends', async ({ newMember }) => {
    const eve = await newMember('Eve');
    const finn = await newMember('Finn');

    await eve.page.goto('/diary/new');
    await eve.page.getByLabel('Title').fill('Only for friends');
    await eve.page.getByRole('textbox', { name: 'Body' }).pressSequentially('A quiet word.');
    await eve.page.getByLabel('Visibility').selectOption('Friends only');
    await eve.page.getByRole('button', { name: 'Post' }).click();
    await expect(eve.page.getByRole('heading', { name: 'Only for friends' })).toBeVisible();
    const entry = eve.page.url();

    await finn.page.goto(`/diary/listMember/${eve.id}`);
    await expect(finn.page.getByText('No diary entries to show.')).toBeVisible();
    expect((await finn.page.request.get(entry)).status()).toBe(404);

    await finn.page.goto(`/member/${eve.id}`);
    await finn.page.getByRole('link', { name: 'Send a friend request' }).click();
    await finn.page.getByRole('button', { name: 'Send request' }).click();
    await expect(finn.page).not.toHaveURL(/\/friend\/link/);

    await eve.page.goto('/friend/requests');
    await eve.page.getByRole('listitem').filter({ hasText: 'Finn' }).getByRole('button', { name: 'Accept' }).click();
    await expect(eve.page.getByText('Friend request accepted.')).toBeVisible();

    await finn.page.goto(`/diary/listMember/${eve.id}`);
    await finn.page.getByRole('link', { name: 'Only for friends' }).click();
    await expect(finn.page.getByText('A quiet word.')).toBeVisible();
});

test('the tags a link preview is drawn from name an entry open to the web, and no other page', async ({ newMember, newVisitor }) => {
    const { page } = await newMember('Gail');
    const named = page.locator('meta[property="og:title"]');

    await page.goto('/diary/new');
    const site = (await named.getAttribute('content')) ?? '';
    await page.getByLabel('Title').fill('Open to everyone');
    await page.getByRole('textbox', { name: 'Body' }).pressSequentially('Come and see.');
    await page.getByLabel('Visibility').selectOption('Anyone on the web');
    await page.getByRole('button', { name: 'Post' }).click();
    await expect(named).toHaveAttribute('content', 'Open to everyone');
    const entry = page.url();

    await page.getByRole('link', { name: 'Timeline' }).click();
    await expect(page).toHaveURL(/\/timeline$/);
    await expect(named).toHaveAttribute('content', site);

    const visitor = await newVisitor();
    await visitor.goto(entry);
    await expect(visitor.locator('meta[property="og:title"]')).toHaveAttribute('content', 'Open to everyone');
});
