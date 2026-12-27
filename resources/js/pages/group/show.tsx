import { Head, Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Plus } from 'lucide-react';
import { useConfirm } from '@/components/confirm-dialog';
import { RequestNoteDialog } from '@/components/request-note-dialog';
import { RequestNoteText } from '@/components/request-note-text';
import { CountPill } from '@/components/count-pill';
import { CivilDate, Timestamp } from '@/components/timestamp';
import { BoardStamp, EventBoardStamp } from '@/pages/community/board-stamp';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { membersPhrase, unreadMessagesPhrase } from '@/lib/count-phrase';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { Upcoming } from './calendar/upcoming';
import type { CalendarEvent, Entry } from './calendar/types';
import type { PersonTile, PageProps } from '@/types';
import { GroupAbout } from '../community/group-about';
import type { CommunityRoleSlug, EventSummary, GroupAbout as GroupAboutData, TopicSummary } from '../community/types';
import { BoardCards } from '@/components/sections/board-cards';
import { GroupGrid, type HomeGroup } from '@/components/sections/group-grid';
import { HOME_CARD, HomeSection } from '@/components/sections/home-section';
import { PeopleGrid } from '@/components/sections/people-grid';
import { type HomePhoto, PhotoGrid } from '@/components/sections/photo-grid';
import { ProfileHeader, type HeaderProfile } from '@/components/sections/profile-header';
import { type VideoData, YoutubeVideos } from '@/components/youtube-videos';

interface GroupIdentity extends HeaderProfile {
    bioVideos: VideoData[];
    memberCount: number;
    categoryName: string | null;
    registerPolicy: 'open' | 'approval'; // drives the join-button label
}

interface GroupShowProps extends PageProps {
    group: GroupIdentity;
    viewerRole: CommunityRoleSlug | null;
    isPending: boolean;
    isTransferNominee: boolean; // the viewer is the pending admin-transfer nominee → the accept/reject card
    transferNote: string | null;
    canManage: boolean;
    canJoin: boolean;
    canLeave: boolean;
    leavingAiAccounts: string[];
    members: PersonTile[];
    categoryGroups: (HomeGroup & { memberCount: number })[];
    recentTopics: TopicSummary[] | null; // null → the viewer may not read the boards
    canPostTopic: boolean;
    recentEvents: EventSummary[] | null;
    canPostEvent: boolean;
    canViewTalk: boolean; // the talk unit is on AND the viewer may read this group's talk
    talkPreview: { body: string; authorName: string | null; createdAt: string } | null;
    talkUnread: number; // the viewer's own unread here; 0 for a non-member, who holds no cursor
    recentPhotos: HomePhoto[];
    about: GroupAboutData;
    upcoming: { entries: Entry[]; events: CalendarEvent[] } | null; // null → the viewer may not read the calendar
}

/** See docs/internals/modern-frame.md, "What the member and group pages may not do". */
export default function GroupShow() {
    const t = useT();
    const confirm = useConfirm();
    const today = useDateFormat().siteDay(new Date().toISOString())!;
    const {
        group, viewerRole, isPending, isTransferNominee, transferNote, canManage, canJoin, canLeave, leavingAiAccounts, members,
        categoryGroups, recentTopics, canPostTopic, recentEvents, canPostEvent, canViewTalk,
        talkPreview, talkUnread, recentPhotos, about, upcoming, enabledFeatures,
    } = usePage<GroupShowProps>().props;

    const [asking, setAsking] = useState(false);
    const awaiting = useRef<HTMLParagraphElement>(null);
    const join = () => (group.registerPolicy === 'approval' ? setAsking(true) : router.post(`/groups/${group.id}/join`));
    const leave = async () => {
        const description = leavingAiAccounts.length > 0 ? t('Your AI accounts leave with you: :names', { names: leavingAiAccounts.join(t(', ')) }) : undefined;
        if (await confirm({ title: t('Leave this %community%?'), description, confirmLabel: t('Leave this %community%'), danger: true })) {
            router.post(`/groups/${group.id}/quit`);
        }
    };

    const memberListHref = `/groups/${group.id}/members`;
    const hasActions = isPending || canJoin || canLeave || canManage;

    return (
        <>
            <Head title={group.name} />

            {isTransferNominee && (
                <section className={`${HOME_CARD} space-y-3 px-4 py-4 sm:px-5`}>
                    <p className="text-sm">{t('The administrator of this %community% asks you to take over the administration.')}</p>
                    <RequestNoteText note={transferNote} />
                    <div className="flex gap-3">
                        <Button type="button" onClick={() => router.post(`/groups/${group.id}/members/transfer/accept`)}>
                            {t('Accept')}
                        </Button>
                        <Button type="button" variant="secondary" onClick={() => router.post(`/groups/${group.id}/members/transfer/reject`)}>
                            {t('Decline')}
                        </Button>
                    </div>
                </section>
            )}

            <ProfileHeader
                profile={group}
                as="h1"
                shape="square"
                clampBio={false}
                afterBio={<YoutubeVideos videos={group.bioVideos} className="mt-3 max-w-md" />}
                meta={
                    <div className="mt-0.5 space-y-0.5 text-sm text-muted-foreground">
                        {group.categoryName && <p>{group.categoryName}</p>}
                        <p>
                            <Link href={memberListHref} className="text-link hover:underline">
                                {membersPhrase(t, group.memberCount)}
                            </Link>
                        </p>
                    </div>
                }
                actions={
                    hasActions ? (
                        <div className="mt-3 space-y-3">
                            {isPending && (
                                <div className="flex flex-col items-start gap-2">
                                    <p ref={awaiting} tabIndex={-1} className="text-sm text-muted-foreground outline-none">{t('Your join request is awaiting approval.')}</p>
                                    <Button type="button" size="sm" variant="secondary" onClick={() => router.post(`/groups/${group.id}/join/cancel`)}>
                                        {t('Cancel request')}
                                    </Button>
                                </div>
                            )}

                            {(canJoin || canLeave) && (
                                <div className="flex flex-wrap gap-3">
                                    {canJoin && (
                                        <Button type="button" onClick={join}>
                                            {group.registerPolicy === 'approval' ? t('Request to join') : t('Join')}
                                        </Button>
                                    )}
                                    {canLeave && (
                                        <Button type="button" variant="secondary" onClick={leave}>
                                            {t('Leave this %community%')}
                                        </Button>
                                    )}
                                </div>
                            )}

                            {canManage && (
                                <div className="flex flex-wrap gap-4 text-sm">
                                    <Link href={`/groups/edit?id=${group.id}`} className="touch-room-2 text-link hover:underline">
                                        {t('Edit %community%')}
                                    </Link>
                                    <Link href={`/groups/${group.id}/members/manage`} className="touch-room-2 text-link hover:underline">
                                        {t('Manage members')}
                                    </Link>
                                    {enabledFeatures.stickers && (canViewTalk || recentTopics !== null || recentEvents !== null) && (
                                        <Link href={`/groups/${group.id}/stickers`} className="touch-room-2 text-link hover:underline">
                                            {t('Stickers')}
                                        </Link>
                                    )}
                                    {viewerRole === 'admin' && (
                                        <Link href={`/groups/${group.id}/members/pending`} className="touch-room-2 text-link hover:underline">
                                            {t('Pending members')}
                                        </Link>
                                    )}
                                </div>
                            )}
                        </div>
                    ) : undefined
                }
            />

            {/* The empty state carries the entrance too: a group whose talk has not started is the
                one that needs a way in. */}
            {canViewTalk && (
                <HomeSection
                    title={
                        <>
                            {t('Talk')}
                            {/* The pill in `right` is beside the heading, not inside a control, so
                                its number would belong to nothing. */}
                            {talkUnread > 0 && <span className="sr-only"> {unreadMessagesPhrase(t, talkUnread)}</span>}
                        </>
                    }
                    icon={CONTENT_KINDS.talk.icon}
                    right={<CountPill count={talkUnread} />}
                >
                    <Link
                        href={`/groups/${group.id}/talk`}
                        className="flex items-center gap-2 rounded-xl border border-border px-3.5 py-3 transition-colors hover:bg-muted/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <span className="min-w-0 flex-1 truncate text-sm">
                            {talkPreview === null ? (
                                <span className="text-muted-foreground">{t('Nothing has been said in this talk yet.')}</span>
                            ) : (
                                <>
                                    <span className="text-muted-foreground">{talkPreview.authorName ?? t('%Withdrawn_member%')}</span>
                                    {/* Same separator as the room list: one preview idiom. */}
                                    {': '}
                                    {talkPreview.body}
                                </>
                            )}
                        </span>
                        {talkPreview !== null && (
                            <Timestamp at={talkPreview.createdAt} preset="relative" className="shrink-0 text-xs text-muted-foreground" />
                        )}
                    </Link>
                </HomeSection>
            )}

            {upcoming !== null && <Upcoming group={group} today={today} canWrite={canPostEvent} entries={upcoming.entries} events={upcoming.events} />}

            {recentTopics !== null && (
                <HomeSection title={t('Recent %topics%')} icon={CONTENT_KINDS.topic.icon} viewAll={{ label: t('View all'), href: `/groups/${group.id}/topics` }}>
                    {recentTopics.length === 0 ? (
                        <p className="text-sm text-muted-foreground">{t('No %topics% to show.')}</p>
                    ) : (
                        <BoardCards
                            icon={CONTENT_KINDS.topic.icon}
                            rows={recentTopics.map((topic) => ({
                                id: topic.id,
                                href: `/topics/${topic.id}`,
                                name: topic.name,
                                date: <BoardStamp commentCount={topic.commentCount} bumpedAt={topic.bumpedAt} />,
                                commentCount: topic.commentCount,
                            }))}
                        />
                    )}
                    {canPostTopic && (
                        <div className="mt-3">
                            <ActionLink href={`/groups/${group.id}/topics/new`} variant="outline" size="sm">
                                <Plus className="size-4" strokeWidth={2.25} aria-hidden />
                                {t('Create a %topic%')}
                            </ActionLink>
                        </div>
                    )}
                </HomeSection>
            )}

            {recentEvents !== null && (
                <HomeSection title={t('Recent events')} icon={CONTENT_KINDS.event.icon} viewAll={{ label: t('View all'), href: `/groups/${group.id}/events` }}>
                    {recentEvents.length === 0 ? (
                        <p className="text-sm text-muted-foreground">{t('No events to show.')}</p>
                    ) : (
                        <BoardCards
                            icon={CONTENT_KINDS.event.icon}
                            rows={recentEvents.map((event) => ({
                                id: event.id,
                                href: `/events/${event.id}`,
                                name: event.name,
                                date: (
                                    <>
                                        {t('Open date')}: <CivilDate value={event.openDate} time={event.openTime} weekday />
                                        <EventBoardStamp commentCount={event.commentCount} bumpedAt={event.bumpedAt} />
                                    </>
                                ),
                                commentCount: event.commentCount,
                                participantCount: event.participantCount,
                                part: event.part,
                            }))}
                        />
                    )}
                    {canPostEvent && (
                        <div className="mt-3">
                            <ActionLink href={`/groups/${group.id}/events/new`} variant="outline" size="sm">
                                <Plus className="size-4" strokeWidth={2.25} aria-hidden />
                                {t('Create an event')}
                            </ActionLink>
                        </div>
                    )}
                </HomeSection>
            )}

            {members.length > 0 && (
                <HomeSection title={t('Members')} icon={CONTENT_KINDS.member.icon} viewAll={{ label: t('View all'), href: memberListHref }}>
                    <PeopleGrid people={members} />
                </HomeSection>
            )}

            <div className={`${HOME_CARD} px-4 py-4 sm:px-5`}>
                <GroupAbout about={about} />
            </div>

            {/* Sideways rather than deeper: a group's category is public to anyone who may open this
                page, so the groups filed under it are a way on from here. */}
            {categoryGroups.length > 0 && (
                <HomeSection title={t('%Communities% in the same category')} icon={CONTENT_KINDS.group.icon}>
                    <GroupGrid
                        groups={categoryGroups.map((related) => ({
                            ...related,
                            caption: membersPhrase(t, related.memberCount),
                        }))}
                    />
                </HomeSection>
            )}

            {recentPhotos.length > 0 && (
                <HomeSection title={t('Recent photos')} icon={CONTENT_KINDS.photo.icon} viewAll={{ label: t('View all'), href: `/groups/${group.id}/photos` }}>
                    <PhotoGrid photos={recentPhotos} />
                </HomeSection>
            )}
            <RequestNoteDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('Request to join')}
                description={t('This %community% requires admin approval. Send a join request to :name?', { name: group.name })}
                submitLabel={t('Request to join')}
                url={`/groups/${group.id}/join`}
                focusAfter={awaiting}
            />
        </>
    );
}

