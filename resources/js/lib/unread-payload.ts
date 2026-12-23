import type { TalkNavRooms, UnreadCounts } from '@/types';

/** What `GET /unread-counts` answers with, in one read. */
export interface UnreadPayload {
    unread: UnreadCounts;
    talkNavRooms: TalkNavRooms | null;
}

/**
 * Both move or neither does: the groups badge counts the rooms listed directly under it, so a
 * refresh that replaced the counts alone would leave a zeroed badge above a row still claiming five.
 * One write, too: a page can start landing after a first write, and a second would cancel it
 * (lib/page-landing.ts).
 */
export function withUnreadPayload<T extends object>(props: T, payload: UnreadPayload): T & UnreadPayload {
    // Null rooms are a value here, not an absence: talk switched off between two reads has to clear
    // the rooms the sidebar is still holding.
    return { ...props, unread: payload.unread, talkNavRooms: payload.talkNavRooms };
}
