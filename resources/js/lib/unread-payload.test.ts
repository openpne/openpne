import assert from 'node:assert/strict';
import { test } from 'node:test';
import { type UnreadPayload, withUnreadPayload } from './unread-payload.ts';

const counts = { friendRequests: 0, unreadMessages: 0, notifications: 0, groupTalks: 1 };

const room = { id: 7, name: 'Book club', imageUrl: null, color: null, unread: 5, muted: false };

const held = { name: 'SNS', unread: counts, talkNavRooms: { rooms: [room], hasMore: false } };

test('one response replaces both props and leaves the rest', () => {
    const payload: UnreadPayload = { unread: { ...counts, notifications: 3 }, talkNavRooms: { rooms: [], hasMore: false } };

    assert.deepEqual(withUnreadPayload(held, payload), { name: 'SNS', ...payload });
});

/** A read taken after the room was opened says zero in both places, and both have to hear it. */
test('a refresh that zeroes the badge zeroes the room it was counting', () => {
    const next = withUnreadPayload(held, {
        unread: { ...counts, groupTalks: 0 },
        talkNavRooms: { rooms: [{ ...room, unread: 0 }], hasMore: false },
    });

    assert.equal(next.unread.groupTalks, 0);
    assert.equal(next.talkNavRooms?.rooms[0]?.unread, 0);
});

test('a null room list is written, not skipped', () => {
    // Talk switched off between two reads: the sidebar must lose the rooms it is still holding.
    assert.equal(withUnreadPayload(held, { unread: counts, talkNavRooms: null }).talkNavRooms, null);
});
