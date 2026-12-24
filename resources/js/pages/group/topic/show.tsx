import { BodyWithCards } from '@/components/body-with-cards';
import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { Head, router, usePage } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { RowMenu } from '@/components/row/row-menu';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { useConfirm } from '@/components/confirm-dialog';
import { Heading } from '@/components/ui/heading';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { useCommentForm } from '@/lib/use-comment-form';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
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
    reactionVocabulary: ReactionOption[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function GroupTopicShow() {
    const t = useT();
    const confirm = useConfirm();
    const { group, topic, thread, canComment, canEdit, canDelete, joinPending, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const topicReactions = useReactions(topicReactionEndpoints, renderGeneration);
    const bodyReactions = rowReactions(topic.id, topic.reactions, reactionVocabulary, canComment ? topicReactions : null);

    const commentUrl = `/topics/${topic.id}/comments`;
    const { form, rows, sending: commentSending, setShrinking, submit: submitComment } = useCommentForm(commentUrl);

    const deleteTopic = async () => {
        if (await confirm({ title: t('Delete this %topic%?'), description: topic.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/topics/${topic.id}/delete`);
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
                <DetailReactionChips reactions={bodyReactions} />

            </Panel>

            <BoardComments board="/topics" postId={topic.id} thread={thread} canComment={canComment} sending={commentSending} rows={rows} reactionEndpoints={topicCommentReactionEndpoints} reactionVocabulary={reactionVocabulary} renderGeneration={renderGeneration}>
                {canComment ? (
                    <Panel title={t('Post a comment')}>
                        <form onSubmit={submitComment} className="space-y-3">
                            <Field label={t('Comment')} htmlFor="comment_body" error={form.errors.body}>
                                <Textarea id="comment_body" required={form.data.poll === null} rows={5} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} />
                            </Field>
                            <ImagesField id="comment_images" label={t('Attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} onBusy={setShrinking} />
                            <PollField draft={form.data.poll} onChange={(poll) => form.setData('poll', poll)} errors={form.errors} />
                            <Button type="submit" loading={form.processing} disabled={form.data.poll === null && form.data.body.trim() === ''}>
                                {t('Post comment')}
                            </Button>
                        </form>
                    </Panel>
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
