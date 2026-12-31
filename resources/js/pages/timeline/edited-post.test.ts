import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { LinkCardData } from '@/components/link-card';
import { withEditedPost } from './edited-post.ts';
import type { TimelinePostEntry } from './types.ts';

const card = { url: 'https://example.com/a', title: 'A' } as LinkCardData;
const post = (body: string, linkCard: LinkCardData | null): TimelinePostEntry => ({ id: 1, body, linkCard, linkCardControl: null, mentions: [], tags: [], videos: [], editedAt: null }) as unknown as TimelinePostEntry;
const cardAfter = (body: string) => withEditedPost({ post: post('see https://example.com/a', card) }, post(body, null)).post.linkCard;

test('the card already drawn stays while the first link is still its own', () => {
    assert.equal(cardAfter('look at https://example.com/a now'), card);
});

test('the card goes when its link is no longer the first', () => {
    assert.equal(cardAfter('see https://example.com/ab'), null);
    assert.equal(cardAfter('see https://example.com/b and https://example.com/a'), null);
    assert.equal(cardAfter('see nothing'), null);
});

test('a page that holds the post nowhere is left as it was', () => {
    const props = { canPost: true };
    assert.deepEqual(withEditedPost(props, post('x', null)), props);
});

test("the author's control goes and stays with the card, and the edit's own answer wins", () => {
    const control = { url: '/linkCardVisibility/timeline/1', link: 'https://example.com/a', hidden: false };
    const after = (body: string, answered: object) => withEditedPost({ post: { ...post('see https://example.com/a', card), linkCardControl: control } }, { ...post(body, null), linkCardControl: null, ...answered }).post;

    assert.deepEqual(after('still https://example.com/a', {}).linkCardControl, control);
    assert.equal(after('see nothing', {}).linkCardControl, null);
    // Taken off already on the server: the card the page still holds must not come back.
    const hidden = { ...control, hidden: true };
    const off = (body: string) => withEditedPost({ post: { ...post('see https://example.com/a', null), linkCardControl: hidden } }, { ...post(body, null), linkCardControl: null }).post.linkCardControl;
    assert.deepEqual(off('still https://example.com/a'), hidden);
    assert.equal(off('now https://example.com/b'), null);
    assert.equal(after('still https://example.com/a', { linkCardControl: hidden }).linkCard, null);
    assert.deepEqual(after('still https://example.com/a', { linkCardControl: hidden }).linkCardControl, hidden);
});

test('a linked poll comes and goes with the edit', () => {
    const poll = { id: 5 } as TimelinePostEntry['linkedPoll'];
    const after = (from: TimelinePostEntry['linkedPoll'], to: TimelinePostEntry['linkedPoll']) => withEditedPost({ posts: { data: [{ ...post('before', null), linkedPoll: from }] } }, { ...post('after', null), linkedPoll: to }).posts.data[0]?.linkedPoll;
    const kept = (body: string) => withEditedPost({ post: { ...post('see https://sns.example.com/polls/5', null), linkedPoll: poll } }, { ...post(body, null), linkedPoll: null }).post.linkedPoll;

    assert.equal(after(null, poll), poll);
    assert.equal(after(poll, null), null);
    // Not attached yet on the server, and its link is still there.
    assert.equal(kept('look at https://sns.example.com/polls/5 now'), poll);
    assert.equal(kept('see https://sns.example.com/polls/6'), null);
});
