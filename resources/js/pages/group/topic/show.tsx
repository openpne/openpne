import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useRef, useState } from 'react';
import { Pencil, Trash2 } from 'lucide-react';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { Polls } from '@/components/polls/poll';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { RowMenu } from '@/components/row/row-menu';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { useConfirm } from '@/components/confirm-dialog';
import { RichBody } from '@/components/rich-body';
import { Heading } from '@/components/ui/heading';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useOwnComment } from '@/lib/use-own-comment';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { PageProps } from '@/types';
import { BoardComments } from '@/pages/group/board-comments';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { topicCommentReactionEndpoints, topicReactionEndpoints } from '@/pages/group/reactions';
import type { CommunitySummary, TopicDetail, TopicThread } from '@/pages/community/types';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';
import type { PollDraft } from '@/lib/polls/types';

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

    const form = useForm({ body: '', images: [] as File[], poll: null as PollDraft | null });
    useUnsavedGuard(form.isDirty);
    const rows = useRef<HTMLUListElement>(null);
    const toOwnComment = useOwnComment(rows);
    const [shrinking, setShrinking] = useState(false);
    // From the pick on: a comment sent during the shrink goes by itself when that ends, a question asked meanwhile still open.
    const commentSending = form.processing || shrinking;
    const submitComment = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/topics/${topic.id}/comments`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('body', 'images', 'poll');
                focusAfterSend(document.getElementById('comment_body'));
                toOwnComment();
            },
        });
    };

    const deleteTopic = async () => {
        if (await confirm({ title: t('Delete this %topic%?'), description: topic.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/topics/${topic.id}/delete`);
        }
    };

    return (
        <PostHere value={canComment && !commentSending ? postComment(`/topics/${topic.id}/comments`) : null}>
            <Head title={topic.name} />

            <Heading variant="page">{topic.name}</Heading>

            <Panel bodyClassName="space-y-3">
                <PostByline author={topic.author} at={topic.createdAt} edited={Boolean(topic.editedAt)} menu={<RowMenu link={`/topics/${topic.id}`} items={[...(canEdit ? [{ label: t('Edit'), icon: Pencil, href: `/topics/${topic.id}/edit` }] : []), ...(canDelete ? [{ label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteTopic() }] : [])]} />} />

                <RichBody body={topic.body} bodyHtml={topic.bodyHtml} />
                <LinkCard card={topic.linkCard} control={topic.linkCardControl} />
                <YoutubeVideos videos={topic.videos} />
                <Polls of={topic} />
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
