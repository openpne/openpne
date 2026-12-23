import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { UserText } from '@/components/user-text';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { ImagesField } from '@/components/images-field';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { FirstUseHint } from '@/components/row/first-use-hint';
import { RowMenu } from '@/components/row/row-menu';
import { RowSheetHost } from '@/components/row/row-sheet-host';
import { useRowSheet } from '@/components/row/use-row-sheet';
import { useRowActionsHint } from '@/lib/use-row-actions-hint';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { type FormEvent, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { RichBody } from '@/components/rich-body';
import { CivilDate } from '@/components/timestamp';
import { Heading } from '@/components/ui/heading';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { List, Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { commentsPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { PageProps } from '@/types';
import { BoardCommentRow } from '@/pages/group/board-comment-row';
import { Participation, type RosterState } from '@/pages/group/event/participation';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { eventCommentReactionEndpoints, eventReactionEndpoints } from '@/pages/group/reactions';
import type { CommunitySummary, EventDetail, EventThread } from '@/pages/community/types';

interface ShowProps extends PageProps {
    group: CommunitySummary;
    event: EventDetail;
    thread: EventThread;
    canComment: boolean;
    canEdit: boolean;
    canDelete: boolean;
    joinPending: boolean;
    isParticipant: boolean;
    roster: RosterState;
    isFull: boolean;
    reactionVocabulary: string[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function GroupEventShow() {
    const t = useT();
    const confirm = useConfirm();
    const { group, event, thread, canComment, canEdit, canDelete, joinPending, isParticipant, roster, isFull, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const sheet = useRowSheet();
    const hint = useRowActionsHint();
    const eventReactions = useReactions(eventReactionEndpoints, renderGeneration);
    const reactions = hint.learnedFrom(useReactions(eventCommentReactionEndpoints, renderGeneration));
    const bodyReactions = rowReactions(event.id, event.reactions, reactionVocabulary, canComment ? eventReactions : null);

    // Mirror the OpenPNE 3 pager URL: order dropped when default (desc), page dropped when 1.
    const threadLink = (page: number, ascending: boolean) => {
        const params = new URLSearchParams();
        if (ascending) params.set('order', 'asc');
        if (page > 1) params.set('page', String(page));
        const qs = params.toString();
        return `/events/${event.id}${qs ? `?${qs}` : ''}`;
    };

    const form = useForm({ body: '', images: [] as File[] });
    useUnsavedGuard(form.isDirty);
    const [rsvpSending, setRsvpSending] = useState(false);
    const submitComment = (e: FormEvent) => {
        e.preventDefault();
        // Without it the endpoint takes the post for Classic's participate button (GroupEventCommentController).
        form.transform((data) => ({ ...data, comment: '1' }));
        form.post(`/events/${event.id}/comments`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('body', 'images');
                focusAfterSend(document.getElementById('comment_body'));
            },
        });
    };

    const deleteEvent = async () => {
        if (await confirm({ title: t('Delete this event?'), description: event.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/events/${event.id}/delete`);
        }
    };

    const deleteComment = async (commentId: number, opener: HTMLElement | null = null) => {
        if (await confirm({ title: t('Delete this comment?'), confirmLabel: t('Delete'), danger: true, opener })) {
            router.post(`/events/comments/${commentId}/delete`, {}, { preserveScroll: true });
        }
    };

    return (
        <>
            <Head title={event.name} />

            <Heading variant="page">{event.name}</Heading>

            <Panel bodyClassName="space-y-3">
                <PostByline author={event.author} at={event.createdAt} edited={Boolean(event.editedAt)} menu={<RowMenu items={[...(canEdit ? [{ label: t('Edit'), icon: Pencil, href: `/events/${event.id}/edit` }] : []), ...(canDelete ? [{ label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteEvent() }] : [])]} />} />

                <dl className="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-muted-foreground">{t('Open date')}</dt>
                    <dd>
                        <CivilDate value={event.openDate} weekday />
                        {event.openDateComment && <span className="text-muted-foreground"> ({event.openDateComment})</span>}
                    </dd>
                    {event.area && (
                        <>
                            <dt className="text-muted-foreground">{t('Area')}</dt>
                            <dd className="whitespace-pre-wrap break-words">
                                <UserText text={event.area} />
                                <YoutubeVideos videos={event.areaVideos} className="mt-2 whitespace-normal" />
                            </dd>
                        </>
                    )}
                    {event.applicationDeadline && (
                        <>
                            <dt className="text-muted-foreground">{t('Application deadline')}</dt>
                            <dd><CivilDate value={event.applicationDeadline} weekday /></dd>
                        </>
                    )}
                    <dt className="text-muted-foreground">{t('Count of Member')}</dt>
                    <dd>
                        {event.capacity != null ? `${event.participantCount} / ${event.capacity}` : event.participantCount}
                        {' '}
                        <Link href={`/events/${event.id}/members`} className="text-link hover:underline">
                            {t('See Member List')}
                        </Link>
                    </dd>
                </dl>

                <Participation eventId={event.id} groupId={group.id} isMember={canComment} joinPending={joinPending} isParticipant={isParticipant} roster={roster} isFull={isFull} sending={rsvpSending} onSending={setRsvpSending} commentSending={form.processing} />

                <RichBody body={event.body} bodyHtml={event.bodyHtml} />
                <LinkCard card={event.linkCard} />
                <YoutubeVideos videos={event.videos} />
                <ImageGrid images={event.images} variant="post" className="mt-2" />
                <FileChips files={event.files} className="mt-2" />
                <DetailReactionChips reactions={bodyReactions} />

            </Panel>

            {canComment && thread.comments.length > 0 && <FirstUseHint visible={hint.visible && reactionVocabulary.length > 0} onDismiss={hint.dismiss} />}
            <Panel title={commentsPhrase(t, thread.total)} flush>
                {thread.lastPage > 1 && (
                    <div className="flex items-center justify-between gap-2 border-b border-border px-4 py-2.5 text-sm sm:px-5">
                        {thread.hasOlder && thread.olderPage !== null ? (
                            <Link href={threadLink(thread.olderPage, thread.ascending)} preserveScroll className="text-link hover:underline">
                                {t('Older')}
                            </Link>
                        ) : (
                            <span />
                        )}
                        <Link href={threadLink(1, !thread.ascending)} preserveScroll className="text-link hover:underline">
                            {thread.ascending ? t('View Latest') : t('View Oldest First')}
                        </Link>
                        {thread.hasNewer && thread.newerPage !== null ? (
                            <Link href={threadLink(thread.newerPage, thread.ascending)} preserveScroll className="text-link hover:underline">
                                {t('Newer')}
                            </Link>
                        ) : (
                            <span />
                        )}
                    </div>
                )}

                {thread.comments.length === 0 ? (
                    <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No comments yet.')}</p>
                ) : (
                    <List>
                        {thread.comments.map((comment) => (
                            <BoardCommentRow
                                key={comment.id}
                                comment={comment}
                                onDelete={deleteComment}
                                reactions={rowReactions(comment.id, comment.reactions, reactionVocabulary, canComment ? reactions : null)}
                                onOpenActions={(row) => {
                                    hint.dismiss();
                                    sheet.open(comment.id, row);
                                }}
                            />
                        ))}
                    </List>
                )}
            </Panel>

            {canComment ? (
                <Panel title={t('Post a new event comment')}>
                    <form onSubmit={submitComment} className="space-y-3">
                        <Field label={t('Comment')} htmlFor="comment_body" error={form.errors.body}>
                            <Textarea id="comment_body" required rows={5} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} />
                        </Field>
                        <ImagesField id="comment_images" label={t('Attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} />
                        <Button type="submit" loading={form.processing} disabled={rsvpSending || form.data.body.trim() === ''}>
                            {t('Post comment')}
                        </Button>
                    </form>
                </Panel>
            ) : (
                <Panel>
                    <MembersOnlyNotice groupId={group.id} joinPending={joinPending} message={t('To comment, join this %community% first.')} />
                </Panel>
            )}
            {eventReactions.reactorsFor !== null && <ReactorsDialog url={eventReactions.reactorsUrl(eventReactions.reactorsFor)} emoji={eventReactions.reactorsEmoji} returnFocusTo={eventReactions.reactorsOpener} onClose={eventReactions.closeReactors} />}
            {reactions.reactorsFor !== null && <ReactorsDialog url={reactions.reactorsUrl(reactions.reactorsFor)} emoji={reactions.reactorsEmoji} returnFocusTo={reactions.reactorsOpener} onClose={reactions.closeReactors} />}
            <RowSheetHost
                sheet={sheet}
                spec={(id) => {
                    const comment = thread.comments.find((candidate) => candidate.id === id);
                    if (comment === undefined) {
                        return null;
                    }

                    return {
                        body: comment.body,
                        author: comment.author,
                        createdAt: comment.createdAt,
                        images: comment.images,
                        files: comment.files,
                        chips: canComment ? reactions.chips(comment.id, comment.reactions) : comment.reactions,
                        vocabulary: reactionVocabulary,
                        canReact: canComment,
                        onToggle: (emoji, mine) => reactions.toggle(comment.id, emoji, mine),
                        onShowReactors: canComment ? (opener) => reactions.showReactors(comment.id, undefined, opener) : undefined,
                        onDelete: comment.deletable ? (opener) => void deleteComment(comment.id, opener) : undefined,
                    };
                }}
            />
        </>
    );
}
