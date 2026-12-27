import { AiChip } from '@/components/ai-chip';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Info, MessageCircle, Users } from 'lucide-react';
import { Avatar } from '@/components/avatar';
import { Card } from '@/components/card';
import { CountBadge } from '@/components/entry-row';
import { OwnPartMark } from '@/components/own-part-mark';
import { useConfirm } from '@/components/confirm-dialog';
import { RequestNoteDialog } from '@/components/request-note-dialog';
import { RequestNoteText } from '@/components/request-note-text';
import { CountPill } from '@/components/count-pill';
import { Timestamp } from '@/components/timestamp';
import { BoardStamp } from '@/pages/community/board-stamp';
import { Button } from '@/components/ui/button';
import { List } from '@/components/ui/surface';
import { commentsPhrase, membersPhrase, participantsPhrase, unreadMessagesPhrase } from '@/lib/count-phrase';
import { markedName } from '@/lib/identity-mark';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { ToolRows } from './tools/tool-rows';
import type { ListedTool } from './tools/types';
import { Upcoming } from './calendar/upcoming';
import type { CalendarEvent, Entry } from './calendar/types';
import type { PersonTile, PageProps } from '@/types';
import { GroupAbout } from '../community/group-about';
import type { CommunityRoleSlug, EventSummary, GroupAbout as GroupAboutData, TopicAuthor, TopicSummary } from '../community/types';
import { DayInWords, DayTile } from '@/components/sections/day-tile';
import { GroupGrid, type HomeGroup } from '@/components/sections/group-grid';
import { HomeSection } from '@/components/sections/home-section';
import { PeopleGrid } from '@/components/sections/people-grid';
import { type HomePhoto, PhotoGrid } from '@/components/sections/photo-grid';
import { AddRow, SectionRow } from '@/components/sections/section-row';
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
    talkPreview: { body: string; author: TopicAuthor | null; createdAt: string } | null;
    talkUnread: number; // the viewer's own unread here; 0 for a non-member, who holds no cursor
    tools: ListedTool[] | null; // null → the viewer may not use them
    canPlaceTool: boolean;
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
        talkPreview, talkUnread, recentPhotos, about, upcoming, tools, canPlaceTool, enabledFeatures,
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
                <Card className="space-y-3 px-4 py-4 sm:px-5">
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
                </Card>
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
                    flush
                >
                    <List>
                        {talkPreview === null ? (
                            <SectionRow
                                href={`/groups/${group.id}/talk`}
                                lead={
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-field bg-muted text-muted-foreground">
                                        <CONTENT_KINDS.talk.icon className="size-5" aria-hidden />
                                    </span>
                                }
                                title={t('Nothing has been said in this talk yet.')}
                                titleClassName="text-sm text-muted-foreground"
                            />
                        ) : (
                            <SectionRow
                                href={`/groups/${group.id}/talk`}
                                lead={<AuthorFace author={talkPreview.author} />}
                                title={talkPreview.body}
                                titleClassName="line-clamp-1"
                                meta={
                                    <>
                                        <span className="max-w-full truncate">{talkPreview.author?.name ?? t('%Withdrawn_member%')}</span>
                                        <AiChip isAi={talkPreview.author?.isAi ?? false} />
                                        <Timestamp at={talkPreview.createdAt} preset="relative" />
                                    </>
                                }
                            />
                        )}
                    </List>
                </HomeSection>
            )}

            {upcoming !== null && <Upcoming group={group} today={today} canWrite={canPostEvent} entries={upcoming.entries} events={upcoming.events} />}

            {tools !== null && (tools.length > 0 || canPlaceTool) && (
                <HomeSection title={t('Mini apps')} icon={CONTENT_KINDS.tool.icon} viewAll={tools.length > 0 ? { label: t('View all'), href: `/groups/${group.id}/tools` } : undefined} flush>
                    <List>
                        {tools.length === 0 && <li className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No mini apps yet. A duty roster, a bill to split or a match table can be made by the AI you use and added here for everyone in the %community%.')}</li>}
                        <ToolRows groupId={group.id} tools={tools.slice(0, 5)} />
                        {canPlaceTool && <AddRow href={`/groups/${group.id}/tools/new`}>{t('Add a mini app')}</AddRow>}
                    </List>
                </HomeSection>
            )}

            {recentTopics !== null && (
                <HomeSection title={t('Recent %topics%')} icon={CONTENT_KINDS.topic.icon} viewAll={{ label: t('View all'), href: `/groups/${group.id}/topics` }} flush>
                    <List>
                        {recentTopics.length === 0 && <li className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No %topics% to show.')}</li>}
                        {recentTopics.map((topic) => (
                            <SectionRow
                                key={topic.id}
                                href={`/topics/${topic.id}`}
                                lead={<AuthorFace author={topic.author} />}
                                title={topic.name}
                                meta={
                                    <>
                                        {/* The face alone names the author here, and says nothing aloud. */}
                                        <span className="sr-only">{topic.author === null ? t('%Withdrawn_member%') : markedName(topic.author.name, topic.author.isAi, t)} </span>
                                        <span>
                                            <BoardStamp commentCount={topic.commentCount} bumpedAt={topic.bumpedAt} />
                                        </span>
                                    </>
                                }
                                counts={<CountBadge icon={MessageCircle} count={topic.commentCount} srLabel={commentsPhrase(t, topic.commentCount)} />}
                            />
                        ))}
                        {canPostTopic && <AddRow href={`/groups/${group.id}/topics/new`}>{t('Create a %topic%')}</AddRow>}
                    </List>
                </HomeSection>
            )}

            {recentEvents !== null && (
                <HomeSection title={t('Recent events')} icon={CONTENT_KINDS.event.icon} viewAll={{ label: t('View all'), href: `/groups/${group.id}/events` }} flush>
                    <List>
                        {recentEvents.length === 0 && <li className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No events to show.')}</li>}
                        {recentEvents.map((event) => (
                            <SectionRow
                                key={event.id}
                                href={`/events/${event.id}`}
                                lead={<DayTile value={event.openDate} />}
                                title={event.name}
                                meta={
                                    <>
                                        <DayInWords value={event.openDate} time={event.openTime} />
                                        <span className="hidden sm:inline">
                                            <BoardStamp commentCount={event.commentCount} bumpedAt={event.bumpedAt} />
                                        </span>
                                        <OwnPartMark part={event.part} />
                                    </>
                                }
                                counts={
                                    <>
                                        <CountBadge icon={Users} count={event.participantCount} srLabel={participantsPhrase(t, event.participantCount)} />
                                        <CountBadge icon={MessageCircle} count={event.commentCount} srLabel={commentsPhrase(t, event.commentCount)} />
                                    </>
                                }
                            />
                        ))}
                        {canPostEvent && <AddRow href={`/groups/${group.id}/events/new`}>{t('Create an event')}</AddRow>}
                    </List>
                </HomeSection>
            )}

            {members.length > 0 && (
                <HomeSection title={t('Members')} icon={CONTENT_KINDS.member.icon} viewAll={{ label: t('View all'), href: memberListHref }}>
                    <PeopleGrid people={members} />
                </HomeSection>
            )}

            <HomeSection title={t('About this %community%')} icon={Info}>
                <GroupAbout about={about} />
            </HomeSection>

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

function AuthorFace({ author }: { author: TopicAuthor | null }) {
    return <Avatar id={author?.id ?? 0} name={author?.name ?? ''} src={author?.imageUrl ?? null} color={author?.avatarColor ?? null} isAi={author?.isAi ?? false} size="md" decorative />;
}
