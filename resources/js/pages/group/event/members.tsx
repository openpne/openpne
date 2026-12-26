import { Head, Link, usePage } from '@inertiajs/react';
import { MemberTile } from '@/components/member-tile';
import { Pagination } from '@/components/pagination';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { EventDetail, EventParticipant, PaginatedEventParticipants } from '@/pages/community/types';

interface MembersProps extends PageProps {
    event: EventDetail;
    participants: PaginatedEventParticipants;
    /** In turn, and the first of them only where there are very many. */
    waiting: EventParticipant[];
    waitingCount: number;
}

export default function GroupEventMembers() {
    const t = useT();
    const { event, participants, waiting, waitingCount } = usePage<MembersProps>().props;

    return (
        <>
            <Head title={`${t('Participants')} - ${event.name}`} />

            <p>
                <Link href={`/events/${event.id}`} className="text-link hover:underline">
                    {event.name}
                </Link>
            </p>

            {participants.data.length === 0 ? (
                <Panel>
                    <p className="text-sm text-muted-foreground">{t('No participants yet.')}</p>
                </Panel>
            ) : (
                <>
                    <Panel>
                        <ul className="flex flex-wrap gap-4">
                            {participants.data.map((participant) => (
                                <li key={participant.id} className="w-16">
                                    <MemberTile member={participant} />
                                </li>
                            ))}
                        </ul>
                    </Panel>
                    <Pagination meta={participants.meta} />
                </>
            )}

            {waitingCount > 0 && (
                <Panel title={t('Waiting list')}>
                    <ol className="flex flex-wrap gap-4">
                        {waiting.map((member) => (
                            <li key={member.id} className="w-16">
                                <MemberTile member={member} />
                            </li>
                        ))}
                    </ol>
                    {waitingCount > waiting.length && <p className="mt-3 text-sm text-muted-foreground">{t('and :count more', { count: waitingCount - waiting.length })}</p>}
                </Panel>
            )}
        </>
    );
}
