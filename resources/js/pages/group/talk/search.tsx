import { Head, router, usePage } from '@inertiajs/react';
import { EntryRow } from '@/components/entry-row';
import { KeywordResults, KeywordSearchForm, type SearchEntries } from '@/components/keyword-search';
import { Timestamp } from '@/components/timestamp';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { OpenDayForm } from './open-day';
import type { CommunitySummary, MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';

interface FoundMessage {
    id: number;
    excerpt: string;
    createdAt: string;
    author: MemberRef | null; // null → the author has withdrawn from the SNS
}

interface TalkSearchProps extends PageProps {
    group: CommunitySummary;
    keyword: string;
    hasKeyword: boolean;
    entries: SearchEntries<FoundMessage>;
    streamGeneration: string;
    headUrl: string | null;
}

export default function GroupTalkSearch() {
    const t = useT();
    const { group, keyword, hasKeyword, entries, streamGeneration, headUrl } = usePage<TalkSearchProps>().props;

    return (
        <>
            <Head title={`${hasKeyword ? t('Search results for :keyword', { keyword }) : t('Search the talk')} - ${group.name}`} />
            <KeywordSearchForm action={`/groups/${group.id}/talk/search`} keyword={keyword} placeholder={t('Search by keyword')} autoFocus={!hasKeyword} />
            {!hasKeyword && (
                <Panel title={t('Open the talk at a day')}>
                    <OpenDayForm onOpen={(day) => router.get(`/groups/${group.id}/talk`, { day })} />
                </Panel>
            )}
            {hasKeyword && (
                <KeywordResults keyword={keyword} entries={entries} generation={streamGeneration} headUrl={headUrl}>
                    <Panel flush>
                        <List>
                            {entries.data.map((message) => (
                                <EntryRow
                                    key={message.id}
                                    href={`/groups/${group.id}/talk?m=${message.id}`}
                                    author={message.author}
                                    content={message.excerpt}
                                    contentLines={2}
                                    date={<Timestamp at={message.createdAt} preset="listStamp" />}
                                />
                            ))}
                        </List>
                    </Panel>
                </KeywordResults>
            )}
        </>
    );
}
