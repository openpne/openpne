import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createRestoreRevalidator, restoreReloadOptions, scrollPropNames } from './revalidate-on-restore.ts';

function harness() {
    let reloads = 0;
    const revalidator = createRestoreRevalidator(() => {
        reloads += 1;
    });

    return { revalidator, reloads: () => reloads };
}

test('an ordinary navigation reloads nothing', () => {
    const { revalidator, reloads } = harness();
    revalidator.handleArrival('navigate');

    revalidator.handleNavigate();

    assert.equal(reloads(), 0);
});

test('a restore reloads once its navigate has swapped the stored props in', () => {
    const { revalidator, reloads } = harness();

    revalidator.handlePopstate(true);
    assert.equal(reloads(), 0);

    revalidator.handleNavigate();
    assert.equal(reloads(), 1);

    // The navigation after it came from the server.
    revalidator.handleNavigate();
    assert.equal(reloads(), 1);
});

test('a hash-only popstate is not a restore', () => {
    const { revalidator, reloads } = harness();

    revalidator.handlePopstate(false);
    revalidator.handleNavigate();

    assert.equal(reloads(), 0);
});

test('rapid backs reload once per restore, not once per burst', () => {
    const { revalidator, reloads } = harness();

    // Both popstates land before either navigate does — the sequence history-restore.ts documents.
    revalidator.handlePopstate(true);
    revalidator.handlePopstate(true);
    revalidator.handleNavigate();
    revalidator.handleNavigate();

    assert.equal(reloads(), 2);
});

test('a bfcache return reloads directly: no navigate follows it', () => {
    const { revalidator, reloads } = harness();

    revalidator.handlePageshow(true);

    assert.equal(reloads(), 1);
});

test('a bfcache return absorbs a popstate that announced the same return', () => {
    const { revalidator, reloads } = harness();

    revalidator.handlePopstate(true);
    revalidator.handlePageshow(true);
    assert.equal(reloads(), 1);

    // The navigate that popstate promised never comes; the next real one completes no restore.
    revalidator.handleNavigate();
    assert.equal(reloads(), 1);
});

test('an ordinary pageshow reloads nothing', () => {
    const { revalidator, reloads } = harness();

    revalidator.handlePageshow(false);

    assert.equal(reloads(), 0);
});

test('a back/forward document arrival is completed by the boot navigate', () => {
    const { revalidator, reloads } = harness();
    revalidator.handleArrival('back_forward');

    revalidator.handleNavigate();
    assert.equal(reloads(), 1);

    revalidator.handleNavigate();
    assert.equal(reloads(), 1);
});

test('a reload resets every scroll prop the current page holds, and nothing on a page without one', () => {
    assert.deepEqual(scrollPropNames({ scrollProps: { posts: { pageName: 'before' }, feed: {} } }), ['posts', 'feed']);
    assert.deepEqual(scrollPropNames({}), []);
    assert.deepEqual(scrollPropNames(undefined), []);
});

test('a restore that resets a stream still asks for every prop, and a page without one reloads whole', () => {
    assert.deepEqual(restoreReloadOptions({ props: { posts: [], pollUrl: 'u', streamGeneration: 'g' }, scrollProps: { posts: {} } }), {
        only: ['posts', 'pollUrl', 'streamGeneration'],
        reset: ['posts'],
        headers: { 'X-Stream-Held-Rows': '0' },
    });
    assert.deepEqual(restoreReloadOptions({ props: { title: 'x' } }), { only: [], reset: [] });
});

test('a restore says how many rows of the stream were open, so that as many come back', () => {
    const page = { props: { posts: { data: [1, 2, 3] }, title: 'x' }, scrollProps: { posts: {} } };

    assert.deepEqual(restoreReloadOptions(page).headers, { 'X-Stream-Held-Rows': '3' });
});
