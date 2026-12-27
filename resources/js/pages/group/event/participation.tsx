import { router } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { SlotList, type SlotChoice } from '@/pages/group/event/slot-list';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';

export type RosterState = 'open' | 'closed' | 'expired';

interface ParticipationProps extends SlotChoice {
    eventId: number;
    groupId: number;
    isMember: boolean;
    joinPending: boolean;
    isParticipant: boolean;
    roster: RosterState;
    isFull: boolean;
    /** Whether the organizer lets members wait for a place; who waits already keeps the turn. */
    acceptsWaiting: boolean;
    waitingCount: number;
    /** The reader's own turn, from 1; null when they do not wait. */
    waitingPosition: number | null;
    sending: boolean;
    onSending: (sending: boolean) => void;
    /** The page's comment is on its way, and another visit would abort it. */
    commentSending: boolean;
}

/** Above the day and the place: whether they are in it is what a member opens the event to see. */
export function TakingPart() {
    const t = useT();

    return (
        <p className="flex items-center gap-2 rounded-lg border border-selected/40 bg-tint/10 px-3 py-2 text-base text-foreground">
            <Check className="size-5 shrink-0" strokeWidth={2.5} aria-hidden />
            {t('You are taking part in this event.')}
        </p>
    );
}

export function Participation({ eventId, groupId, isMember, joinPending, isParticipant, roster, isFull, acceptsWaiting, waitingCount, waitingPosition, slots, slotId, waitingSlotId, sending, onSending, commentSending }: ParticipationProps) {
    const t = useT();
    const confirm = useConfirm();

    const post = (path: string, slot?: number) => router.post(path, slot === undefined ? {} : { slot_id: slot }, { preserveScroll: true, onStart: () => onSending(true), onFinish: () => onSending(false) });
    const join = (slot?: number) => post(`/events/${eventId}/participation`, slot);
    const placeGoesOn = slots.length === 0 ? waitingCount > 0 : (slots.find(({ id }) => id === slotId)?.waitingCount ?? 0) > 0;
    const cancel = async () => {
        if (await confirm({ title: t('Cancel your participation in this event?'), description: placeGoesOn ? t('Your place goes to the next on the waiting list.') : undefined, confirmLabel: t('Cancel participation'), cancelLabel: t('Stay in the event'), danger: true })) {
            post(`/events/${eventId}/participation/delete`);
        }
    };

    const isWaiting = waitingPosition !== null && !isParticipant;
    const wait = (slot?: number) => post(`/events/${eventId}/waiting`, slot);
    const stopWaiting = () => post(`/events/${eventId}/waiting/delete`);

    const refusal = roster === 'closed' ? t('This event has closed.') : roster === 'expired' ? t('The application deadline has passed.') : null;
    const fullForReader = isFull && !isParticipant;

    return (
        <div className="space-y-2 text-sm">
            {isParticipant && slots.length > 0 && slotId === null && isMember && refusal === null && <p>{t('Choose a slot.')}</p>}
            {slots.length > 0 && (
                <SlotList slots={slots} slotId={slotId} waitingSlotId={waitingSlotId} isParticipant={isParticipant} waitingPosition={waitingPosition} acceptsWaiting={acceptsWaiting} canChoose={isMember && refusal === null} sending={sending} disabled={commentSending} onJoin={join} onWait={wait} onStopWaiting={stopWaiting} />
            )}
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
                    {(isWaiting || acceptsWaiting) && (
                        <Button variant="secondary" loading={sending} disabled={commentSending} onClick={isWaiting ? stopWaiting : () => wait()}>
                            {isWaiting ? t('Leave the waiting list') : t('Join the waiting list')}
                        </Button>
                    )}
                </>
            ) : isMember && slots.length > 0 && !isParticipant ? null : isMember ? (
                <Button variant={isParticipant ? 'secondary' : 'default'} loading={sending} disabled={commentSending} onClick={isParticipant ? () => void cancel() : () => join()}>
                    {isParticipant ? t('Cancel participation') : t('Participate in this event')}
                </Button>
            ) : (
                <MembersOnlyNotice groupId={groupId} joinPending={joinPending} message={isParticipant ? t('To cancel, join this %community% again first.') : t('To take part in this event, join this %community% first.')} />
            )}
        </div>
    );
}
