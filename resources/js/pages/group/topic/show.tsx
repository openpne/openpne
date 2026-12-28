import { BodyWithCards } from '@/components/body-with-cards';
import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { RowMenu } from '@/components/row/row-menu';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { CommentForm } from '@/components/compose/comment-form';
import { useConfirm } from '@/components/confirm-dialog';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { spent } from '@/lib/spent-page';
import { useDateFormat } from '@/lib/use-date-format';
import { useCommentForm } from '@/lib/use-comment-form';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { OfferedStickers } from '@/lib/stickers/layout';
import type { PageProps } from '@/types';
import { BoardComments } from '@/pages/group/board-comments';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { topicCommentReactionEndpoints, topicReactionEndpoints } from '@/pages/group/reactions';
import type { CommunitySummary, TopicDetail, TopicThread } from '@/pages/community/types';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';

interface ShowProps extends PageProps {
    group: CommunitySummary;
    topic: TopicDetail;
    thread: TopicThread;
    canComment: boolean;
    canEdit: boolean;
    canDelete: boolean;
    joinPending: boolean;
    /** What a comment may be sent as; null while the site has stickers switched off, and for who cannot comment. */
    stickers: OfferedStickers | null;
    reactionVocabulary: ReactionOption[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function GroupTopicShow() {
    const t = useT();
    const date = useDateFormat();
    const confirm = useConfirm();
    const { group, topic, thread, canComment, canEdit, canDelete, joinPending, stickers, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const topicReactions = useReactions(topicReactionEndpoints, renderGeneration);
    const bodyReactions = rowReactions(topic.id, topic.reactions, reactionVocabulary, canComment ? topicReactions : null);

    const commentUrl = `/topics/${topic.id}/comments`;
    const commentForm = useCommentForm(commentUrl, stickers);
    const { rows, sending: commentSending } = commentForm;

    const deleteTopic = async () => {
        if (await confirm({ title: t('Delete this %topic%?'), description: topic.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/topics/${topic.id}/delete`, {}, spent());
        }
    };

    return (
        <PostHere value={canComment && !commentSending ? postComment(commentUrl) : null}>
            <Head title={topic.name} />

            <Heading variant="page">{topic.name}</Heading>

            <Panel bodyClassName="space-y-3">
                <PostByline author={topic.author} at={topic.createdAt} edited={Boolean(topic.editedAt)} menu={<RowMenu link={`/topics/${topic.id}`} items={[...(canEdit ? [{ label: t('Edit'), icon: Pencil, href: `/topics/${topic.id}/edit` }] : []), ...(canDelete ? [{ label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteTopic() }] : [])]} />} />

                <BodyWithCards of={topic} />
                <ImageGrid images={topic.images} variant="post" className="mt-2" />
                <FileChips files={topic.files} className="mt-2" />
                {topic.talk !== null && (
                    <p className="text-sm">
                        <Link href={`/groups/${group.id}/talk?m=${topic.talk.messageId}`} className="inline-flex min-h-6 items-center gap-1 text-link hover:underline">
                            <CONTENT_KINDS.talk.icon className="size-4 shrink-0" aria-hidden />
                            {t('See the talk of :date', { date: date.dayHeadingTitle(topic.talk.at) })}
                        </Link>
                    </p>
                )}
                <DetailReactionChips reactions={bodyReactions} />

            </Panel>

            <BoardComments board="/topics" postId={topic.id} thread={thread} canComment={canComment} sending={commentSending} rows={rows} reactionEndpoints={topicCommentReactionEndpoints} reactionVocabulary={reactionVocabulary} renderGeneration={renderGeneration}>
                {canComment ? (
                    <CommentForm of={commentForm} title={t('Post a comment')} />
                ) : (
                    <Panel>
                        <MembersOnlyNotice groupId={group.id} joinPending={joinPending} message={t('To comment, join this %community% first.')} />
                    </Panel>
                )}
            </BoardComments>

            {topicReactions.reactorsFor !== null && <ReactorsDialog url={topicReactions.reactorsUrl(topicReactions.reactorsFor)} emoji={topicReactions.reactorsEmoji} returnFocusTo={topicReactions.reactorsOpener} onClose={topicReactions.closeReactors} />}
        </PostHere>
    );
}
