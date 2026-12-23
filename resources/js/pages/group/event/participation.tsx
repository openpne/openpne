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
    sending: boolean;
    onSending: (sending: boolean) => void;
    /** The page's comment is on its way, and another visit would abort it. */
    commentSending: boolean;
}

export function Participation({ eventId, groupId, isMember, joinPending, isParticipant, roster, isFull, sending, onSending, commentSending }: ParticipationProps) {
    const t = useT();
    const confirm = useConfirm();

    const post = (path: string) => router.post(path, {}, { preserveScroll: true, onStart: () => onSending(true), onFinish: () => onSending(false) });
    const join = () => post(`/events/${eventId}/participation`);
    const cancel = async () => {
        if (await confirm({ title: t('Cancel your participation in this event?'), confirmLabel: t('Cancel participation'), cancelLabel: t('Stay in the event'), danger: true })) {
            post(`/events/${eventId}/participation/delete`);
        }
    };

    const refusal = roster === 'closed' ? t('This event has closed.') : roster === 'expired' ? t('The application deadline has passed.') : isFull && !isParticipant ? t('This event is full.') : null;

    return (
        <div className="space-y-2 text-sm">
            {isParticipant && <p>{t('You are taking part in this event.')}</p>}
            {refusal !== null ? (
                <p className="text-muted-foreground">{refusal}</p>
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
