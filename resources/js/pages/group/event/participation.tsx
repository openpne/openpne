import { router } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';

export type RosterState = 'open' | 'closed' | 'expired';

interface ParticipationProps {
    eventId: number;
    groupId: number;
    isMember: boolean;
    joinPending: boolean;
    isParticipant: boolean;
    roster: RosterState;
    isFull: boolean;
    waitingCount: number;
    /** The reader's own turn, from 1; null when they do not wait. */
    waitingPosition: number | null;
    sending: boolean;
    onSending: (sending: boolean) => void;
    /** The page's comment is on its way, and another visit would abort it. */
    commentSending: boolean;
}

export function Participation({ eventId, groupId, isMember, joinPending, isParticipant, roster, isFull, waitingCount, waitingPosition, sending, onSending, commentSending }: ParticipationProps) {
    const t = useT();
    const confirm = useConfirm();

    const post = (path: string) => router.post(path, {}, { preserveScroll: true, onStart: () => onSending(true), onFinish: () => onSending(false) });
    const join = () => post(`/events/${eventId}/participation`);
    const cancel = async () => {
        if (await confirm({ title: t('Cancel your participation in this event?'), description: waitingCount > 0 ? t('Your place goes to the next on the waiting list.') : undefined, confirmLabel: t('Cancel participation'), cancelLabel: t('Stay in the event'), danger: true })) {
            post(`/events/${eventId}/participation/delete`);
        }
    };

    const isWaiting = waitingPosition !== null && !isParticipant;
    const wait = () => post(`/events/${eventId}/waiting`);
    const stopWaiting = () => post(`/events/${eventId}/waiting/delete`);

    const refusal = roster === 'closed' ? t('This event has closed.') : roster === 'expired' ? t('The application deadline has passed.') : null;
    const fullForReader = isFull && !isParticipant;

    return (
        <div className="space-y-2 text-sm">
            {isParticipant && <p>{t('You are taking part in this event.')}</p>}
            {!isMember && fullForReader && refusal === null && <p className="text-muted-foreground">{t('This event is full.')}</p>}
            {refusal !== null ? (
                <p className="text-muted-foreground">
                    {refusal}
                    {isWaiting && ` ${t('No place opened for you on the waiting list.')}`}
                </p>
            ) : isMember && fullForReader ? (
                <>
                    {isWaiting ? (
                        <p>{t('You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.', { position: waitingPosition })}</p>
                    ) : (
                        <p className="text-muted-foreground">{t('This event is full.')}</p>
                    )}
                    <Button variant="secondary" loading={sending} disabled={commentSending} onClick={isWaiting ? stopWaiting : wait}>
                        {isWaiting ? t('Leave the waiting list') : t('Join the waiting list')}
                    </Button>
                </>
            ) : isMember ? (
                <Button variant={isParticipant ? 'secondary' : 'default'} loading={sending} disabled={commentSending} onClick={isParticipant ? () => void cancel() : join}>
                    {isParticipant ? t('Cancel participation') : t('Participate in this event')}
                </Button>
            ) : (
                <MembersOnlyNotice groupId={groupId} joinPending={joinPending} message={isParticipant ? t('To cancel, join this %community% again first.') : t('To take part in this event, join this %community% first.')} />
            )}
        </div>
    );
}
