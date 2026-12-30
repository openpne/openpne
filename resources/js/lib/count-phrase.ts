import type { CountBadge } from '@/lib/member-chrome';

type Translate = (key: string, replacements?: Record<string, string | number>) => string;

/**
 * The dictionary is flat — no plural rules — so the singular is picked by hand at exactly one, and
 * the `:count` key carries everything else.
 */
export function badgePhrase(t: Translate, badge: CountBadge, count: number): string {
    return count === 1 ? t(badge.one.key, badge.one.replacements) : t(badge.label.key, { ...badge.label.replacements, count });
}

export function unreadMessagesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 unread message') : t(':count unread messages', { count });
}

/** For a talk listed beside others, whose count stops at 100: the pill says 99+ from there. */
export function unreadTalkPhrase(t: Translate, count: number): string {
    return count > 99 ? t(':count+ unread messages', { count: 99 }) : unreadMessagesPhrase(t, count);
}

export function newMessagesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 new message') : t(':count new messages', { count });
}

export function jumpToUnreadPhrase(t: Translate, count: number): string {
    return count === 1 ? t('Jump to 1 unread message') : t('Jump to :count unread messages', { count });
}

export function foundPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 found') : t(':count found', { count });
}

export function membersPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 member') : t(':count members', { count });
}

export function commentsPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 comment') : t(':count comments', { count });
}

export function repliesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 reply') : t(':count replies', { count });
}

export function participantsPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 participant') : t(':count participants', { count });
}

export function entriesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 entry') : t(':count entries', { count });
}

export function messagesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 message') : t(':count messages', { count });
}

export function happeningDaysPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 day of happenings') : t(':count days of happenings', { count });
}

export function daysWorthPhrase(t: Translate, count: number): string {
    return count === 1 ? t("1 day's worth") : t(":count days' worth", { count });
}

export function responsesPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 response') : t(':count responses', { count });
}

export function morePhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 more') : t(':count more', { count });
}

export function passkeysPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 registered') : t(':count registered', { count });
}

export function recoveryCodesLeftPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 code left') : t(':count codes left', { count });
}

/** `more` is a count that stopped at its cap, never one. */
export function newPostsPhrase(t: Translate, count: number, more: boolean): string {
    if (more) {
        return t(':count+ new posts', { count });
    }

    return count === 1 ? t('1 new post') : t(':count new posts', { count });
}

export function daysLatePhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 day late') : t(':count days late', { count });
}

export function takingPartPhrase(t: Translate, count: number): string {
    return count === 1 ? t('1 taking part') : t(':count taking part', { count });
}

/** How many take part in an event or a slot of it, and out of how many where it has a capacity. */
export function headcountPhrase(t: Translate, taken: number, capacity: number | null): string {
    return capacity === null ? takingPartPhrase(t, taken) : t(':taken of :capacity places taken', { taken, capacity });
}
