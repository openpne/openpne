import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { LinkCardData } from '@/components/link-card';
import { withEditedPost } from './edited-post.ts';
import type { TimelinePostEntry } from './types.ts';

const card = { url: 'https://example.com/a', title: 'A' } as LinkCardData;
const post = (body: string, linkCard: LinkCardData | null): TimelinePostEntry => ({ id: 1, body, linkCard, mentions: [], tags: [], videos: [], editedAt: null }) as unknown as TimelinePostEntry;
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
