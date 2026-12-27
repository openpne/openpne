import { Head, Link, usePage } from '@inertiajs/react';
import { MemberTile } from '@/components/member-tile';
import { Pagination } from '@/components/pagination';
import { Panel } from '@/components/ui/surface';
import { NonMembersPanel } from '@/pages/group/event/non-members';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { EventDetail, EventSlot, EventParticipant, NonMembers, PaginatedEventParticipants } from '@/pages/community/types';

interface MembersProps extends PageProps {
    event: EventDetail;
    participants: PaginatedEventParticipants;
    /** In turn, and the first of them only where there are very many. */
    waiting: EventParticipant[];
    waitingCount: number;
    slots: EventSlot[];
    nonMembers: NonMembers;
}

export default function GroupEventMembers() {
    const t = useT();
    const { event, participants, waiting, waitingCount, slots, nonMembers } = usePage<MembersProps>().props;

    return (
        <>
            <Head title={`${t('Participants')} - ${event.name}`} />

            <p>
                <Link href={`/events/${event.id}`} className="text-link hover:underline">
                    {event.name}
                </Link>
            </p>

            {participants.data.length === 0 ? nonMembers.count === 0 && (
                <Panel>
                    <p className="text-sm text-muted-foreground">{t('No participants yet.')}</p>
                </Panel>
            ) : (
                <>
                    {[null, ...slots].map((slot) => {
                        const inSlot = participants.data.filter(({ slotId }) => slotId === (slot?.id ?? null));

                        return inSlot.length === 0 ? null : (
                            <Panel key={slot?.id ?? 0} title={slot?.name ?? (slots.length > 0 ? t('No slot chosen') : undefined)}>
                                <ul className="flex flex-wrap gap-4">
                                    {inSlot.map((participant) => (
                                        <li key={participant.id} className="w-16">
                                            <MemberTile member={participant} />
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        );
                    })}
                    <Pagination meta={participants.meta} />
                </>
            )}

            <NonMembersPanel eventId={event.id} slots={slots} of={nonMembers} />

            {(slots.length === 0 ? [{ id: null, name: null, waitingCount }] : slots).map((list) => {
                const inTurn = waiting.filter(({ slotId }) => slotId === list.id);

                return list.waitingCount === 0 ? null : (
                    <Panel key={list.id ?? 0} title={list.name === null ? t('Waiting list') : `${t('Waiting list')}: ${list.name}`}>
                        <ol className="flex flex-wrap gap-4">
                            {inTurn.map((member) => (
                                <li key={member.id} className="w-16">
                                    <MemberTile member={member} />
                                </li>
                            ))}
                        </ol>
                        {list.waitingCount > inTurn.length && <p className="mt-3 text-sm text-muted-foreground">{t('and :count more', { count: list.waitingCount - inTurn.length })}</p>}
                    </Panel>
                );
            })}
        </>
    );
}
