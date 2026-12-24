import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { UserText } from '@/components/user-text';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Copy, Pencil, Trash2 } from 'lucide-react';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { Polls } from '@/components/polls/poll';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { RowMenu } from '@/components/row/row-menu';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { type FormEvent, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { RichBody } from '@/components/rich-body';
import { CivilDate } from '@/components/timestamp';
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
import { AddToCalendar } from '@/pages/group/event/add-to-calendar';
import { Participation, type RosterState } from '@/pages/group/event/participation';
import { BoardComments } from '@/pages/group/board-comments';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { eventCommentReactionEndpoints, eventReactionEndpoints } from '@/pages/group/reactions';
import type { CommunitySummary, EventDetail, EventThread } from '@/pages/community/types';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';
import type { PollDraft } from '@/lib/polls/types';

interface ShowProps extends PageProps {
    group: CommunitySummary;
    event: EventDetail;
    thread: EventThread;
    canComment: boolean;
    canEdit: boolean;
    canCopy: boolean;
    canDelete: boolean;
    joinPending: boolean;
    isParticipant: boolean;
    roster: RosterState;
    isFull: boolean;
    reactionVocabulary: ReactionOption[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function GroupEventShow() {
    const t = useT();
    const confirm = useConfirm();
    const { group, event, thread, canComment, canEdit, canCopy, canDelete, joinPending, isParticipant, roster, isFull, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const eventReactions = useReactions(eventReactionEndpoints, renderGeneration);
    const bodyReactions = rowReactions(event.id, event.reactions, reactionVocabulary, canComment ? eventReactions : null);

    const form = useForm({ body: '', images: [] as File[], poll: null as PollDraft | null });
    useUnsavedGuard(form.isDirty);
    const rows = useRef<HTMLUListElement>(null);
    const toOwnComment = useOwnComment(rows);
    const [shrinking, setShrinking] = useState(false);
    // From the pick on: a comment sent during the shrink goes by itself when that ends, a question asked meanwhile still open.
    const commentSending = form.processing || shrinking;
    const [rsvpSending, setRsvpSending] = useState(false);
    const submitComment = (e: FormEvent) => {
        e.preventDefault();
        // Without it the endpoint takes the post for Classic's participate button (GroupEventCommentController).
        form.transform((data) => ({ ...data, comment: '1' }));
        form.post(`/events/${event.id}/comments`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('body', 'images', 'poll');
                focusAfterSend(document.getElementById('comment_body'));
                toOwnComment();
            },
        });
    };

    const deleteEvent = async () => {
        if (await confirm({ title: t('Delete this event?'), description: event.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/events/${event.id}/delete`);
        }
    };

    return (
        <PostHere value={canComment && !commentSending && !rsvpSending ? postComment(`/events/${event.id}/comments`, { comment: '1' }) : null}>
            <Head title={event.name} />

            <Heading variant="page">{event.name}</Heading>

            <Panel bodyClassName="space-y-3">
                <PostByline author={event.author} at={event.createdAt} edited={Boolean(event.editedAt)} menu={<RowMenu link={`/events/${event.id}`} items={[...(canEdit ? [{ label: t('Edit'), icon: Pencil, href: `/events/${event.id}/edit` }] : []), ...(canCopy ? [{ label: t('Create from this event'), icon: Copy, href: `/groups/${group.id}/events/new?copy_of=${event.id}` }] : []), ...(canDelete ? [{ label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteEvent() }] : [])]} />} />

                <dl className="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-muted-foreground">{t('Open date')}</dt>
                    <dd>
                        <CivilDate value={event.openDate} time={event.openTime} weekday />
                        {event.openDateComment && <span className="text-muted-foreground"> ({event.openDateComment})</span>}
                    </dd>
                    {event.area && (
                        <>
                            <dt className="text-muted-foreground">{t('Area')}</dt>
                            <dd className="whitespace-pre-wrap break-words">
                                <UserText text={event.area} />
                            </dd>
                            {/* Across both columns on a phone, where the value's own is too narrow to play a video in. */}
                            {event.areaVideos.length > 0 && (
                                <dd className="col-span-2 my-1 space-y-2 sm:col-span-1 sm:col-start-2">
                                    <YoutubeVideos videos={event.areaVideos} />
                                </dd>
                            )}
                        </>
                    )}
                    {event.applicationDeadline && (
                        <>
                            <dt className="text-muted-foreground">{t('Application deadline')}</dt>
                            <dd><CivilDate value={event.applicationDeadline} weekday /></dd>
                        </>
                    )}
                    <dt className="text-muted-foreground">{t('Number of participants')}</dt>
                    <dd>
                        {event.capacity != null ? `${event.participantCount} / ${event.capacity}` : event.participantCount}
                        {' '}
                        <Link href={`/events/${event.id}/members`} className="text-link hover:underline">
                            {t('See Member List')}
                        </Link>
                    </dd>
                </dl>

                <Participation eventId={event.id} groupId={group.id} isMember={canComment} joinPending={joinPending} isParticipant={isParticipant} roster={roster} isFull={isFull} sending={rsvpSending} onSending={setRsvpSending} commentSending={commentSending} />

                {roster !== 'closed' && <AddToCalendar eventId={event.id} unsaved={form.isDirty} />}

                <RichBody body={event.body} bodyHtml={event.bodyHtml} />
                <LinkCard card={event.linkCard} control={event.linkCardControl} />
                <YoutubeVideos videos={event.videos} />
                <Polls of={event} />
                <ImageGrid images={event.images} variant="post" className="mt-2" />
                <FileChips files={event.files} className="mt-2" />
                <DetailReactionChips reactions={bodyReactions} />

            </Panel>

            <BoardComments board="/events" postId={event.id} thread={thread} canComment={canComment} sending={commentSending} rows={rows} reactionEndpoints={eventCommentReactionEndpoints} reactionVocabulary={reactionVocabulary} renderGeneration={renderGeneration}>
                {canComment ? (
                    <Panel title={t('Post a new event comment')}>
                        <form onSubmit={submitComment} className="space-y-3">
                            <Field label={t('Comment')} htmlFor="comment_body" error={form.errors.body}>
                                <Textarea id="comment_body" required={form.data.poll === null} rows={5} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} />
                            </Field>
                            <ImagesField id="comment_images" label={t('Attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} onBusy={setShrinking} />
                            <PollField draft={form.data.poll} onChange={(poll) => form.setData('poll', poll)} errors={form.errors} />
                            <Button type="submit" loading={form.processing} disabled={rsvpSending || (form.data.poll === null && form.data.body.trim() === '')}>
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

            {eventReactions.reactorsFor !== null && <ReactorsDialog url={eventReactions.reactorsUrl(eventReactions.reactorsFor)} emoji={eventReactions.reactorsEmoji} returnFocusTo={eventReactions.reactorsOpener} onClose={eventReactions.closeReactors} />}
        </PostHere>
    );
}
