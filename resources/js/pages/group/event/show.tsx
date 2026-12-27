import { BodyWithCards } from '@/components/body-with-cards';
import { PostByline } from '@/components/post-byline';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { YoutubeVideos } from '@/components/youtube-videos';
import { UserText } from '@/components/user-text';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CalendarRange, Copy, Pencil, Trash2 } from 'lucide-react';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { RowMenu } from '@/components/row/row-menu';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { useState } from 'react';
import { CommentForm } from '@/components/compose/comment-form';
import { useConfirm } from '@/components/confirm-dialog';
import { CivilDate } from '@/components/timestamp';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { headcountPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { useCommentForm } from '@/lib/use-comment-form';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { OfferedStickers } from '@/lib/stickers/layout';
import type { PageProps } from '@/types';
import { AddToCalendar } from '@/pages/group/event/add-to-calendar';
import { LinkYears, type YearCandidate } from '@/pages/group/event/link-years';
import type { SlotChoice } from '@/pages/group/event/slot-list';
import { Participation, type RosterState } from '@/pages/group/event/participation';
import { BoardComments } from '@/pages/group/board-comments';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { eventCommentReactionEndpoints, eventReactionEndpoints } from '@/pages/group/reactions';
import type { CommunitySummary, EventDetail, EventThread } from '@/pages/community/types';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';

interface ShowProps extends PageProps, SlotChoice {
    group: CommunitySummary;
    event: EventDetail;
    thread: EventThread;
    canComment: boolean;
    canEdit: boolean;
    canCopy: boolean;
    canDelete: boolean;
    /** How many times the occasion has been held, this one included; 0 for one held once. */
    years: number;
    yearCandidates: YearCandidate[];
    joinPending: boolean;
    isParticipant: boolean;
    roster: RosterState;
    isFull: boolean;
    acceptsWaiting: boolean;
    waitingCount: number;
    waitingPosition: number | null;
    /** What a comment may be sent as; null while the site has stickers switched off, and for who cannot comment. */
    stickers: OfferedStickers | null;
    reactionVocabulary: ReactionOption[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function GroupEventShow() {
    const t = useT();
    const confirm = useConfirm();
    const { group, event, thread, canComment, canEdit, canCopy, canDelete, years, yearCandidates, joinPending, isParticipant, roster, isFull, acceptsWaiting, waitingCount, waitingPosition, slots, slotId, waitingSlotId, stickers, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const eventReactions = useReactions(eventReactionEndpoints, renderGeneration);
    const bodyReactions = rowReactions(event.id, event.reactions, reactionVocabulary, canComment ? eventReactions : null);

    const commentUrl = `/events/${event.id}/comments`;
    // Without it the endpoint takes the post for Classic's participate button (GroupEventCommentController).
    const commentExtra = { comment: '1' };
    const commentForm = useCommentForm(commentUrl, stickers, commentExtra);
    const { rows, sending: commentSending } = commentForm;
    const [linking, setLinking] = useState(false);
    const [rsvpSending, setRsvpSending] = useState(false);

    const deleteEvent = async () => {
        if (await confirm({ title: t('Delete this event?'), description: event.name, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/events/${event.id}/delete`);
        }
    };

    return (
        <PostHere value={canComment && !commentSending && !rsvpSending ? postComment(commentUrl, commentExtra) : null}>
            <Head title={event.name} />

            <Heading variant="page">{event.name}</Heading>

            <Panel bodyClassName="space-y-3">
                <PostByline author={event.author} at={event.createdAt} edited={Boolean(event.editedAt)} menu={<RowMenu link={`/events/${event.id}`} items={[...(canEdit ? [{ label: t('Edit'), icon: Pencil, href: `/events/${event.id}/edit` }] : []), ...(canCopy ? [{ label: t('Create from this event'), icon: Copy, href: `/groups/${group.id}/events/new?copy_of=${event.id}` }] : []), ...(yearCandidates.length > 0 ? [{ label: t('Put together with other years'), icon: CalendarRange, onSelect: () => setLinking(true) }] : []), ...(canDelete ? [{ label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteEvent() }] : [])]} />} />

                <dl className="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-muted-foreground">{t('Open date')}</dt>
                    <dd>
                        <CivilDate value={event.openDate} time={event.openTime} weekday />
                        {event.openDateComment && <span className="text-muted-foreground"> ({event.openDateComment})</span>}
                    </dd>
                    {years > 1 && (
                        <>
                            <dt className="text-muted-foreground">{t('Year by year')}</dt>
                            <dd>
                                <Link href={`/events/${event.id}/years`} className="text-link hover:underline">
                                    {t('See the other years')}
                                </Link>
                            </dd>
                        </>
                    )}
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
                        {event.capacity != null ? headcountPhrase(t, event.participantCount, event.capacity) : event.participantCount}
                        <Link href={`/events/${event.id}/members`} className="block text-link hover:underline">
                            {t('See Member List')}
                        </Link>
                        {canEdit && (
                            <Link href={`/events/${event.id}/members#add-non-member`} className="block text-link hover:underline">
                                {t('Add someone without an account')}
                            </Link>
                        )}
                    </dd>
                    {waitingCount > 0 && (
                        <>
                            <dt className="text-muted-foreground">{t('Waiting list')}</dt>
                            <dd>{waitingCount}</dd>
                        </>
                    )}
                </dl>

                <Participation eventId={event.id} groupId={group.id} isMember={canComment} joinPending={joinPending} isParticipant={isParticipant} roster={roster} isFull={isFull} acceptsWaiting={acceptsWaiting} waitingCount={waitingCount} waitingPosition={waitingPosition} slots={slots} slotId={slotId} waitingSlotId={waitingSlotId} sending={rsvpSending} onSending={setRsvpSending} commentSending={commentSending} />

                {roster !== 'closed' && <AddToCalendar eventId={event.id} unsaved={commentForm.form.isDirty} />}

                <BodyWithCards of={event} />
                <ImageGrid images={event.images} variant="post" className="mt-2" />
                <FileChips files={event.files} className="mt-2" />
                <DetailReactionChips reactions={bodyReactions} />

            </Panel>

            <BoardComments board="/events" postId={event.id} thread={thread} canComment={canComment} sending={commentSending} rows={rows} reactionEndpoints={eventCommentReactionEndpoints} reactionVocabulary={reactionVocabulary} renderGeneration={renderGeneration}>
                {canComment ? (
                    <CommentForm of={commentForm} title={t('Post a new event comment')} held={rsvpSending} />
                ) : (
                    <Panel>
                        <MembersOnlyNotice groupId={group.id} joinPending={joinPending} message={t('To comment, join this %community% first.')} />
                    </Panel>
                )}
            </BoardComments>

            {yearCandidates.length > 0 && <LinkYears eventId={event.id} candidates={yearCandidates} open={linking} onClose={() => setLinking(false)} />}

            {eventReactions.reactorsFor !== null && <ReactorsDialog url={eventReactions.reactorsUrl(eventReactions.reactorsFor)} emoji={eventReactions.reactorsEmoji} returnFocusTo={eventReactions.reactorsOpener} onClose={eventReactions.closeReactors} />}
        </PostHere>
    );
}
