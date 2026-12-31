import { Head, usePage } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import { EntryRow } from '@/components/entry-row';
import { KeywordResults, KeywordSearchForm, type SearchEntries } from '@/components/keyword-search';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { CivilDate, Timestamp } from '@/components/timestamp';
import { FoundIn } from '@/components/found-in';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { SEARCH_KIND_LABELS, type SearchKind } from '@/lib/member-chrome';
import { focused } from '@/lib/return-focus';
import { useReactions } from '@/lib/reactions/use-reactions';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import type { PageProps } from '@/types';
import { ActivityRow, type CommunityActivityEntry } from '../community/activity-row';
import { CommunityRow } from '../community/community-row';
import type { CommunitySummary, MemberRef } from '../community/types';
import { DiaryRow } from '../diary/diary-row';
import type { DiarySummary } from '../diary/types';
import { calendarPath, type Repeat } from '../group/calendar/types';
import { useWhen } from '../group/calendar/when';
import { TimelineFeedList } from '../timeline/feed-list';
import { timelineReactionEndpoints } from '../timeline/reactions';
import type { TimelinePostEntry } from '../timeline/types';
import type { ReactionOption } from '@/lib/reactions/types';
import type { IdentityColor } from '@/components/sections/identity-visual';

interface FoundText {
    id: number;
    excerpt: string;
    createdAt: string;
}

interface FoundTalkMessage extends FoundText {
    author: MemberRef | null; // null → the author has withdrawn from the SNS
    group: { id: number; name: string };
}

interface FoundDirectMessage extends FoundText {
    isOwn: boolean;
    counterpart: MemberRef | null; // null → the withdrawn members' one conversation
}

interface FoundCalendarEntry {
    id: number;
    title: string;
    day: string; // Y-m-d; of one that repeats, the next or the last
    time: string | null; // H:i
    start: string;
    repeats: Repeat | null;
    place: string | null;
    excerpt: string | null; // of the note
    group: { id: number; name: string; imageUrl: string | null; color: IdentityColor | null } | null; // null → the viewer's own
    author: MemberRef | null; // the viewer, on their own
}

type Results =
    | { kind: 'diary'; entries: SearchEntries<DiarySummary> }
    | { kind: 'timeline'; entries: SearchEntries<TimelinePostEntry> }
    | { kind: 'topic' | 'event'; entries: SearchEntries<CommunityActivityEntry> }
    | { kind: 'calendar'; entries: SearchEntries<FoundCalendarEntry> }
    | { kind: 'group'; entries: SearchEntries<CommunitySummary> }
    | { kind: 'talk'; entries: SearchEntries<FoundTalkMessage> }
    | { kind: 'message'; entries: SearchEntries<FoundDirectMessage> };

type SearchProps = PageProps &
    Results & {
        searchKinds: SearchKind[];
        keyword: string;
        hasKeyword: boolean;
        /** Where a search that found nothing would have found something. */
        foundIn: (SearchKind | 'member')[];
        streamGeneration: string;
        headUrl: string | null;
        reactionVocabulary: ReactionOption[];
    };

export default function SearchIndex() {
    const t = useT();
    const { props } = usePage<SearchProps>();
    const { kind, keyword, hasKeyword, entries, streamGeneration, headUrl } = props;

    // Someone going through the kinds stays in their row.
    const [toWrite] = useState(() => !hasKeyword && !hasCoarsePointer() && !focused()?.closest('nav')?.querySelector('[href^="/search/"]'));

    return (
        <>
            <Head title={hasKeyword ? t('Search results for :keyword', { keyword }) : t('Search')} />
            <KeywordSearchForm
                action={`/search/${kind}`}
                keyword={keyword}
                autoFocus={toWrite}
                placeholder={kind === 'group' ? t('Search by %community% name') : t('Search by keyword')}
            />
            {hasKeyword && (
                <KeywordResults
                    keyword={keyword}
                    entries={entries}
                    generation={streamGeneration}
                    headUrl={headUrl}
                    nothing={t('Nothing in :kind matched ":keyword".', { kind: t(SEARCH_KIND_LABELS[kind].key), keyword })}
                    foundIn={<FoundIn kinds={props.foundIn} keyword={props.keyword} />}
                    elsewhere={
                        kind === 'diary' || kind === 'topic' || kind === 'event'
                            ? t('Comments are not searched. The tabs above search other kinds of posts.')
                            : kind === 'timeline'
                              ? t('Replies are not searched. The tabs above search other kinds of posts.')
                              : t('The tabs above search other kinds of posts.')
                    }
                >
                    <Rows />
                </KeywordResults>
            )}
        </>
    );
}

function Rows() {
    const { props } = usePage<SearchProps>();

    switch (props.kind) {
        case 'diary':
            return <RowList>{props.entries.data.map((diary) => <DiaryRow key={diary.id} diary={diary} rich />)}</RowList>;
        case 'timeline':
            return <TimelineRows posts={props.entries.data} />;
        case 'calendar':
            return <RowList>{props.entries.data.map((entry) => <CalendarRow key={entry.id} entry={entry} />)}</RowList>;
        case 'group':
            return <RowList>{props.entries.data.map((group) => <CommunityRow key={group.id} group={group} />)}</RowList>;
        case 'talk':
            return <RowList>{props.entries.data.map((message) => <TalkRow key={message.id} message={message} />)}</RowList>;
        case 'message':
            return <RowList>{props.entries.data.map((message) => <DirectMessageRow key={message.id} message={message} />)}</RowList>;
        default:
            return <RowList>{props.entries.data.map((entry) => <ActivityRow key={entry.id} entry={entry} />)}</RowList>;
    }
}

function RowList({ children }: { children: ReactNode }) {
    return (
        <Panel flush>
            <List>{children}</List>
        </Panel>
    );
}

function CalendarRow({ entry }: { entry: FoundCalendarEntry }) {
    const t = useT();
    const when = useWhen();

    return (
        <EntryRow
            href={`${calendarPath(entry.group?.id ?? null)}?day=${entry.day}`}
            {...(entry.group === null ? { author: entry.author, bylineNote: t('Only you') } : { group: entry.group })}
            content={entry.title}
            excerpt={[entry.place, entry.excerpt].filter(Boolean).join(' ')}
            date={
                <>
                    <CivilDate value={entry.day} time={entry.time} weekday />
                    {/* Not a note, which a phone leaves out: the day alone reads as the only one. */}
                    {entry.repeats !== null && ` (${when.rhythm(entry.repeats, entry.start)})`}
                </>
            }
            // Whose it is has no other place on a phone.
            metaBelowOnPhone={entry.group !== null}
        />
    );
}

function TalkRow({ message }: { message: FoundTalkMessage }) {
    return (
        <EntryRow
            href={`/groups/${message.group.id}/talk?m=${message.id}`}
            author={message.author}
            bylineNote={message.group.name}
            content={message.excerpt}
            contentLines={2}
            date={<Timestamp at={message.createdAt} preset="listStamp" />}
        />
    );
}

/** Led by the other person whoever wrote it, as the conversation it opens is in the list of them. */
function DirectMessageRow({ message }: { message: FoundDirectMessage }) {
    const t = useT();

    return (
        <EntryRow
            href={`/messages/${message.counterpart?.id ?? 'withdrawn'}?m=${message.id}`}
            author={message.counterpart}
            bylineNote={message.isOwn ? t('Sent by you') : undefined}
            content={message.excerpt}
            contentLines={2}
            date={<Timestamp at={message.createdAt} preset="listStamp" />}
        />
    );
}

function TimelineRows({ posts }: { posts: TimelinePostEntry[] }) {
    const { reactionVocabulary, streamGeneration } = usePage<SearchProps>().props;
    const reactions = useReactions(timelineReactionEndpoints, streamGeneration);

    return (
        <>
            <TimelineFeedList posts={posts} reactions={reactions} reactionVocabulary={reactionVocabulary} />
            {reactions.reactorsFor !== null && (
                <ReactorsDialog
                    url={reactions.reactorsUrl(reactions.reactorsFor)}
                    emoji={reactions.reactorsEmoji}
                    returnFocusTo={reactions.reactorsOpener}
                    onClose={reactions.closeReactors}
                />
            )}
        </>
    );
}
