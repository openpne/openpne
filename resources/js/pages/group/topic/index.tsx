import { Head, usePage } from '@inertiajs/react';
import { EntryRow } from '@/components/entry-row';
import { Pagination } from '@/components/pagination';
import { BoardSearchForm } from '@/pages/community/board-search-form';
import { BoardStamp } from '@/pages/community/board-stamp';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { CommunitySummary, PaginatedTopics } from '@/pages/community/types';

interface IndexProps extends PageProps {
    group: CommunitySummary;
    topics: PaginatedTopics;
    canPost: boolean;
    keyword?: string;
}

export default function GroupTopicIndex() {
    const t = useT();
    const { group, topics, keyword = '' } = usePage<IndexProps>().props;

    return (
        <>
            <Head title={`${t('%Topics%')} - ${group.name}`} />
            <BoardSearchForm id="group_topic_keyword" base={`/groups/${group.id}/topics`} keyword={keyword} />
            {topics.data.length === 0 ? (
                <Panel>
                    <p className="text-sm text-muted-foreground">
                        {keyword ? t('Your search ":keyword" did not match any %topics%.', { keyword }) : t('No %topics% to show.')}
                    </p>
                </Panel>
            ) : (
                <>
                    <Panel flush>
                        <List>
                            {topics.data.map((topic) => (
                                <EntryRow
                                    key={topic.id}
                                    href={`/topics/${topic.id}`}
                                    author={topic.author}
                                    content={topic.name}
                                    date={<BoardStamp commentCount={topic.commentCount} bumpedAt={topic.bumpedAt} />}
                                    commentCount={topic.commentCount}
                                    metaBelowOnPhone
                                />
                            ))}
                        </List>
                    </Panel>
                    <Pagination meta={topics.meta} />
                </>
            )}
        </>
    );
}
