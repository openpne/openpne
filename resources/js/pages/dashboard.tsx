import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChartColumn, Mail, UserPlus, Users, X } from 'lucide-react';
import { type ReactNode, useId } from 'react';
import { List, ListRow, Panel, stretchedLink } from '@/components/ui/surface';
import { Tip } from '@/components/ui/tooltip';
import { inZone } from '@/components/timestamp';
import { useT } from '@/lib/i18n';
import { isHomeComponent } from '@/lib/member-chrome';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';
import { ActivityRow, type CommunityActivityEntry } from './community/activity-row';
import { DiaryRow } from './diary/diary-row';
import type { DiarySummary } from './diary/types';
import { FirstStepsCard, type FirstStep } from './home/first-steps';
import { HomeBlocks, type HomeBlock } from './home/home-blocks';
import { SiteNotice, type SiteNoticeBody } from './home/site-notice';
import { WelcomePanel } from './home/welcome';
import { TimelineRow } from './timeline/timeline-row';
import type { TimelinePostSummary } from './timeline/types';

interface Announcements {
    friendRequests: number;
    unreadMessages: number;
    groupApprovals: { groupId: number; groupName: string; count: number }[];
    adminTransfers: { groupId: number; groupName: string }[];
    /** By deadline, the first to end first; `morePolls` counts those left out. */
    polls: { id: number; question: string; groupName: string; closesAt: string; url: string }[];
    morePolls: number;
}

interface DashboardProps extends PageProps {
    announcements: Announcements;
    newcomer: boolean;
    friendDiaries: DiarySummary[];
    commentedDiaries: DiarySummary[];
    diaries: DiarySummary[];
    timeline: TimelinePostSummary[];
    groupActivity: CommunityActivityEntry[];
    myDiaries: DiarySummary[];
    firstSteps: FirstStep[];
    /** Empty where `/` serves the other home page. */
    notice: SiteNoticeBody | null;
    blocks?: HomeBlock[];
}

/**
 * What waits for the member's answer under a heading of its own, then their unread messages. The unread-notification count stays with the bell
 * (docs/internals/notifications.md, "The three layers").
 */
function AnnouncementsPanel({ announcements }: { announcements: Announcements }) {
    const t = useT();
    const titleId = useId();
    const date = useDateFormat();
    const features = usePage<PageProps>().props.enabledFeatures;
    // Each notice links into the unit it belongs to (the server already reports it as nothing).
    const friendRequests = features.friend ? announcements.friendRequests : 0;
    const unreadMessages = features.directMessage ? announcements.unreadMessages : 0;
    const groupApprovals = features.group ? announcements.groupApprovals : [];
    const adminTransfers = features.group ? announcements.adminTransfers : [];
    const { polls, morePolls } = features.group && features.polls ? announcements : { polls: [], morePolls: 0 };

    const awaiting = friendRequests + groupApprovals.length + adminTransfers.length + polls.length > 0;

    return (
        <>
            {awaiting && (
                <Panel flush title={t('Waiting for your answer')}>
                    <List>
                        {adminTransfers.map((transfer) => (
                            <ListRow key={transfer.groupId} rowLink chevron>
                                <Users className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                                <span className="min-w-0 flex-1 wrap-anywhere text-sm text-foreground">
                                    <Link href={`/groups/${transfer.groupId}`} className={stretchedLink}>
                                        {t('The administrator of :name asks you to take over the administration.', { name: transfer.groupName })}
                                    </Link>
                                </span>
                            </ListRow>
                        ))}
                        {groupApprovals.map((approval) => (
                            <ListRow key={approval.groupId} rowLink chevron>
                                <Users className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                                <span className="min-w-0 flex-1 wrap-anywhere text-sm text-foreground">
                                    <Link href={`/groups/${approval.groupId}/members/pending`} className={stretchedLink}>
                                        {approval.count === 1
                                            ? t('1 join request for :community', { community: approval.groupName })
                                            : t(':count join requests for :community', { count: approval.count, community: approval.groupName })}
                                    </Link>
                                </span>
                            </ListRow>
                        ))}
                        {friendRequests > 0 && (
                            <ListRow rowLink chevron>
                                <UserPlus className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                                <span className="min-w-0 flex-1 wrap-anywhere text-sm text-foreground">
                                    <Link href="/friend/requests" className={stretchedLink}>
                                        {friendRequests === 1 ? t('1 pending %friend% request') : t(':count pending %friend% requests', { count: friendRequests })}
                                    </Link>
                                </span>
                            </ListRow>
                        )}
                        {polls.map((poll) => (
                            <ListRow key={poll.id} rowLink>
                                <ChartColumn className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                                <span className="min-w-0 flex-1 wrap-anywhere text-sm text-foreground">
                                    <Link id={`${titleId}-poll-${poll.id}`} href={poll.url} className={stretchedLink}>
                                        {poll.question}
                                    </Link>
                                    <span className="block text-xs text-muted-foreground">
                                        {t('Poll in :community, until :time', { community: poll.groupName, time: `${date.dayHeading(poll.closesAt)} ${date.clockTime(poll.closesAt)}${inZone(date.zoneName(poll.closesAt))}` })}
                                    </span>
                                </span>
                                <Tip label={t('Leave this poll unanswered')}>
                                    <button
                                        type="button"
                                        aria-describedby={`${titleId}-poll-${poll.id}`}
                                        onClick={() => router.post(`/polls/${poll.id}/pass`, {}, { preserveScroll: true })}
                                        className="relative z-10 -my-2 -mr-3 flex size-11 shrink-0 items-center justify-center rounded text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    >
                                        <X className="size-4" aria-hidden />
                                    </button>
                                </Tip>
                            </ListRow>
                        ))}
                        {morePolls > 0 && (
                            <ListRow>
                                <span className="text-sm text-muted-foreground">{morePolls === 1 ? t('1 more poll to answer') : t(':count more polls to answer', { count: morePolls })}</span>
                            </ListRow>
                        )}
                    </List>
                </Panel>
            )}
            {unreadMessages > 0 && (
                <section aria-labelledby={titleId}>
                    <h2 id={titleId} className="sr-only">
                        {t('Notices')}
                    </h2>
                    <Panel flush>
                        <List>
                            <ListRow rowLink chevron>
                                <Mail className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                                <span className="min-w-0 flex-1 wrap-anywhere text-sm text-foreground">
                                    <Link href="/messages" className={stretchedLink}>
                                        {unreadMessages === 1
                                            ? t('1 conversation with new messages')
                                            : t(':count conversations with new messages', { count: unreadMessages })}
                                    </Link>
                                </span>
                            </ListRow>
                        </List>
                    </Panel>
                </section>
            )}
        </>
    );
}

function DigestSection({ title, viewAllHref, children }: { title: string; viewAllHref: string; children: ReactNode }) {
    const t = useT();
    return (
        <Panel
            flush
            title={title}
            right={
                <Link href={viewAllHref} className="touch-room-3 shrink-0 text-xs text-link hover:underline">
                    {t('View all')}
                </Link>
            }
        >
            <List>{children}</List>
        </Panel>
    );
}

export default function Dashboard() {
    const t = useT();
    const { auth, announcements, newcomer, friendDiaries, diaries, commentedDiaries, timeline, groupActivity, myDiaries, firstSteps, enabledFeatures, notice, modernHome, blocks } =
        usePage<DashboardProps>().props;
    const user = auth.user;

    if (!user) {
        return null;
    }

    // A switched-off unit sends no rows, so the lengths alone say whether any section renders.
    const nothingToShow = [friendDiaries, diaries, commentedDiaries, myDiaries, groupActivity, timeline].every((rows) => rows.length === 0);

    return (
        <>
            <Head title={t("What's new")} />
            {isHomeComponent('dashboard', modernHome) && <h1 className="sr-only">{t("What's new")}</h1>}

            <SiteNotice notice={notice} />

            <AnnouncementsPanel announcements={announcements} />

            <FirstStepsCard steps={firstSteps} />

            {newcomer
                ? firstSteps.length === 0 && <WelcomePanel name={user.name} enabledFeatures={enabledFeatures} />
                : nothingToShow && (
                      <Panel>
                          <p className="text-sm text-muted-foreground">{t('There are no new posts.')}</p>
                      </Panel>
                  )}

            {/* A section's rows arrive empty once its unit is switched off; the check keeps the
                header and its deep links from outliving them. */}
            <HomeBlocks
                order={blocks}
                blocks={{
                    friendDiaries: enabledFeatures.diary && enabledFeatures.friend && friendDiaries.length > 0 && (
                        <DigestSection title={t('%Diaries% of %My_friends%')} viewAllHref="/diary/listFriend">
                            {friendDiaries.map((diary) => (
                                <DiaryRow key={diary.id} diary={diary} />
                            ))}
                        </DigestSection>
                    ),
                    diaries: enabledFeatures.diary && diaries.length > 0 && (
                        <DigestSection title={t('Latest %diaries%')} viewAllHref="/diary/list">
                            {diaries.map((diary) => (
                                <DiaryRow key={diary.id} diary={diary} />
                            ))}
                        </DigestSection>
                    ),
                    commentedDiaries: enabledFeatures.diary && commentedDiaries.length > 0 && (
                        <DigestSection title={t('%Diary% Comment History')} viewAllHref="/diary/comment/history">
                            {commentedDiaries.map((diary) => (
                                <DiaryRow key={diary.id} diary={diary} />
                            ))}
                        </DigestSection>
                    ),
                    myDiaries: enabledFeatures.diary && myDiaries.length > 0 && (
                        <DigestSection title={t('My recent %diaries%')} viewAllHref={`/diary/listMember/${user.id}`}>
                            {myDiaries.map((diary) => (
                                <DiaryRow key={diary.id} diary={diary} />
                            ))}
                        </DigestSection>
                    ),
                    groupActivity: enabledFeatures.group && groupActivity.length > 0 && (
                        <DigestSection title={t('Recent %community% activity')} viewAllHref="/groups/recent">
                            {groupActivity.map((entry) => (
                                <ActivityRow key={`${entry.kind}-${entry.id}`} entry={entry} />
                            ))}
                        </DigestSection>
                    ),
                    timeline: enabledFeatures.timeline && timeline.length > 0 && (
                        <DigestSection title={t('%Activity%')} viewAllHref="/timeline">
                            {timeline.map((post) => (
                                <TimelineRow key={post.id} post={post} />
                            ))}
                        </DigestSection>
                    ),
                }}
            />
        </>
    );
}
