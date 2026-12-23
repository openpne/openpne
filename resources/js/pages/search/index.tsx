import { Head, router, usePage } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { LoadOlder } from '@/components/load-older';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { SearchSubmitButton } from '@/components/search-submit-button';
import { StreamHead } from '@/components/stream-empty';
import { Input } from '@/components/ui/input';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { SearchKind } from '@/lib/member-chrome';
import { useReactions } from '@/lib/reactions/use-reactions';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';
import { ActivityRow, type CommunityActivityEntry } from '../community/activity-row';
import { CommunityRow } from '../community/community-row';
import type { CommunitySummary } from '../community/types';
import { DiaryRow } from '../diary/diary-row';
import type { DiarySummary } from '../diary/types';
import { TimelineFeedList } from '../timeline/feed-list';
import { timelineReactionEndpoints } from '../timeline/reactions';
import type { TimelinePostEntry } from '../timeline/types';

/** `searchedTo` is how far back the last request read when it stopped short of a full page; null at a full page or the end. */
interface Entries<Row> {
    data: Row[];
    searchedTo: string | null;
}

type Results =
    | { kind: 'diary'; entries: Entries<DiarySummary> }
    | { kind: 'timeline'; entries: Entries<TimelinePostEntry> }
    | { kind: 'topic' | 'event'; entries: Entries<CommunityActivityEntry> }
    | { kind: 'group'; entries: Entries<CommunitySummary> };

type SearchProps = PageProps &
    Results & {
        searchKinds: SearchKind[];
        keyword: string;
        hasKeyword: boolean;
        streamGeneration: string;
        headUrl: string | null;
        viewerId: number;
        reactionVocabulary: string[];
    };

export default function SearchIndex() {
    const t = useT();
    const { props } = usePage<SearchProps>();
    const { kind, keyword, hasKeyword } = props;

    return (
        <>
            <Head title={hasKeyword ? t('Search results for :keyword', { keyword }) : t('Search')} />
            {/* Keyed so a tab, a back or a fresh search shows the keyword its results answer. */}
            <SearchForm key={`${kind}:${keyword}`} kind={kind} keyword={keyword} />
            {hasKeyword && <SearchResults />}
        </>
    );
}

function SearchForm({ kind, keyword }: { kind: SearchKind; keyword: string }) {
    const t = useT();
    const [input, setInput] = useState(keyword);
    const [searching, setSearching] = useState(false);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        router.get(`/search/${kind}`, input === '' ? {} : { keyword: input }, {
            preserveState: true,
            onStart: () => setSearching(true),
            onFinish: () => setSearching(false),
        });
    };

    return (
        <form onSubmit={submit} role="search">
            <div className="relative">
                <label htmlFor="search_keyword" className="sr-only">
                    {t('Keyword')}
                </label>
                <Input
                    id="search_keyword"
                    type="search"
                    enterKeyHint="search"
                    placeholder={kind === 'group' ? t('Search by %community% name') : t('Search by keyword')}
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    variant="search"
                />
                <SearchSubmitButton loading={searching} />
            </div>
        </form>
    );
}

function SearchResults() {
    const t = useT();
    const date = useDateFormat();
    const { props } = usePage<SearchProps>();
    const { keyword, entries, streamGeneration, headUrl } = props;
    const { searchedTo } = entries;
    const searchedDay = searchedTo === null ? null : date.siteDay(searchedTo);
    const found = entries.data.length > 0;

    return (
        <>
            <StreamHead headUrl={headUrl} />
            <LoadOlder
                data="entries"
                generation={streamGeneration}
                end={t('No older results.')}
                label={searchedTo === null ? undefined : t('Search older entries')}
            >
                {found ? (
                    <Rows />
                ) : (
                    searchedTo === null && (
                        <Panel>
                            <p className="text-sm text-muted-foreground">
                                {headUrl ? t('No older results.') : t('Nothing matched ":keyword".', { keyword })}
                            </p>
                        </Panel>
                    )
                )}
                {/* Always mounted, so a reader who presses for older entries and gets none hears how far the search has come. */}
                <p role="status" className={searchedTo === null ? 'sr-only' : 'pt-4 text-center text-sm text-muted-foreground'}>
                    {searchedDay !== null &&
                        (found
                            ? t('Searched back to :date.', { date: date.civilDate(searchedDay) })
                            : t('Nothing found back to :date.', { date: date.civilDate(searchedDay) }))}
                </p>
            </LoadOlder>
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
        case 'group':
            return <RowList>{props.entries.data.map((group) => <CommunityRow key={group.id} group={group} />)}</RowList>;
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

function TimelineRows({ posts }: { posts: TimelinePostEntry[] }) {
    const { viewerId, reactionVocabulary, streamGeneration } = usePage<SearchProps>().props;
    const reactions = useReactions(timelineReactionEndpoints, streamGeneration);

    return (
        <>
            <TimelineFeedList posts={posts} viewerId={viewerId} reactions={reactions} reactionVocabulary={reactionVocabulary} />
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
