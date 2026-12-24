import { Head, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { KeywordResults, KeywordSearchForm, type SearchEntries } from '@/components/keyword-search';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { SearchKind } from '@/lib/member-chrome';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { PageProps } from '@/types';
import { ActivityRow, type CommunityActivityEntry } from '../community/activity-row';
import { CommunityRow } from '../community/community-row';
import type { CommunitySummary } from '../community/types';
import { DiaryRow } from '../diary/diary-row';
import type { DiarySummary } from '../diary/types';
import { TimelineFeedList } from '../timeline/feed-list';
import { timelineReactionEndpoints } from '../timeline/reactions';
import type { TimelinePostEntry } from '../timeline/types';
import type { ReactionOption } from '@/lib/reactions/types';

type Results =
    | { kind: 'diary'; entries: SearchEntries<DiarySummary> }
    | { kind: 'timeline'; entries: SearchEntries<TimelinePostEntry> }
    | { kind: 'topic' | 'event'; entries: SearchEntries<CommunityActivityEntry> }
    | { kind: 'group'; entries: SearchEntries<CommunitySummary> };

type SearchProps = PageProps &
    Results & {
        searchKinds: SearchKind[];
        keyword: string;
        hasKeyword: boolean;
        streamGeneration: string;
        headUrl: string | null;
        viewerId: number;
        reactionVocabulary: ReactionOption[];
    };

export default function SearchIndex() {
    const t = useT();
    const { props } = usePage<SearchProps>();
    const { kind, keyword, hasKeyword, entries, streamGeneration, headUrl } = props;

    return (
        <>
            <Head title={hasKeyword ? t('Search results for :keyword', { keyword }) : t('Search')} />
            <KeywordSearchForm
                action={`/search/${kind}`}
                keyword={keyword}
                placeholder={kind === 'group' ? t('Search by %community% name') : t('Search by keyword')}
            />
            {hasKeyword && (
                <KeywordResults keyword={keyword} entries={entries} generation={streamGeneration} headUrl={headUrl}>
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
