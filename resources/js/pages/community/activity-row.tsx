import { EntryRow } from '@/components/entry-row';
import { CivilDate } from '@/components/timestamp';
import { BoardStamp, EventBoardStamp } from './board-stamp';
import type { OwnPart } from './types';
import { useT } from '@/lib/i18n';
import type { IdentityColor } from '@/components/sections/identity-visual';

export interface CommunityActivityEntry {
    kind: 'topic' | 'event';
    id: number;
    name: string;
    commentCount: number;
    participantCount: number | null; // event roster size; null on topics (no roster)
    openDate: string | null; // Y-m-d on events; null on topics
    openTime: string | null; // H:i, on an event that has one
    group: { id: number; name: string; imageUrl: string | null; color: IdentityColor | null };
    bumpedAt: string;
    part?: OwnPart | null; // in the lists of events alone
}

/** The group, not a member, is the byline subject: bumped_at is the last commenter's instant when
 *  there is a comment, so an author byline would misattribute the row. */
export function ActivityRow({ entry }: { entry: CommunityActivityEntry }) {
    const t = useT();
    return (
        <EntryRow
            href={entry.kind === 'topic' ? `/topics/${entry.id}` : `/events/${entry.id}`}
            group={entry.group}
            content={entry.name}
            // An event's open date names its kind. A phone leaves the note out: there only a topic's
            // date is labelled as a comment or a post.
            bylineNote={entry.kind === 'topic' ? t('%Topic%') : undefined}
            date={
                entry.openDate === null ? (
                    <BoardStamp commentCount={entry.commentCount} bumpedAt={entry.bumpedAt} />
                ) : (
                    <>
                        {t('Open date')}: <CivilDate value={entry.openDate} time={entry.openTime} />
                        <EventBoardStamp commentCount={entry.commentCount} bumpedAt={entry.bumpedAt} />
                    </>
                )
            }
            commentCount={entry.commentCount}
            participantCount={entry.participantCount ?? 0}
            part={entry.part}
            metaBelowOnPhone
        />
    );
}
