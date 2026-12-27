import { Button } from '@/components/ui/button';
import { headcountPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import type { EventSlot } from '@/pages/community/types';

export interface SlotChoice {
    slots: EventSlot[];
    /** The one the reader takes part in. */
    slotId: number | null;
    /** The one they wait for. */
    waitingSlotId: number | null;
}

interface SlotListProps extends SlotChoice {
    isParticipant: boolean;
    waitingPosition: number | null;
    acceptsWaiting: boolean;
    /** Whether the reader may change anything now: a member, and the roster is open. */
    canChoose: boolean;
    sending: boolean;
    disabled: boolean;
    onJoin: (slotId: number) => void;
    onWait: (slotId: number) => void;
    onStopWaiting: () => void;
}

/** The jobs or times of an event, each with how many are in and the reader's own way in. */
export function SlotList({ slots, slotId, waitingSlotId, isParticipant, waitingPosition, acceptsWaiting, canChoose, sending, disabled, onJoin, onWait, onStopWaiting }: SlotListProps) {
    const t = useT();

    return (
        <ul aria-label={t('Slots')} className="divide-y divide-border rounded-lg border border-border">
            {slots.map((slot) => {
                const isMine = isParticipant && slot.id === slotId;
                const isFull = slot.capacity !== null && slot.participantCount >= slot.capacity;
                const waitsHere = !isParticipant && waitingPosition !== null && slot.id === waitingSlotId;
                // Full, with nothing for the reader to press.
                const shut = isFull && (isParticipant || (!acceptsWaiting && !waitsHere));
                const label = !isFull ? (isParticipant ? t('Change to this slot') : t('Participate')) : waitsHere ? t('Leave the waiting list') : t('Join the waiting list');
                const press = () => (!isFull ? onJoin(slot.id) : waitsHere ? onStopWaiting() : onWait(slot.id));

                return (
                    <li key={slot.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2">
                        <div className="min-w-0 flex-1 basis-40">
                            <p id={`slot-${slot.id}`} className="break-words">
                                {slot.name}
                            </p>
                            <p className="text-muted-foreground">
                                {headcountPhrase(t, slot.participantCount, slot.capacity)}
                                {slot.waitingCount > 0 && ` ・ ${t('Waiting list')} ${slot.waitingCount}`}
                            </p>
                            {isMine && <p>{t('You are taking part in this slot.')}</p>}
                            {waitsHere && isFull && canChoose && <p>{t('You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.', { position: waitingPosition })}</p>}
                        </div>
                        {canChoose && !isMine && !shut && (
                            <Button variant={!isFull && !isParticipant ? 'default' : 'secondary'} loading={sending} disabled={disabled} aria-describedby={`slot-${slot.id}`} onClick={press}>
                                {label}
                            </Button>
                        )}
                        {!isMine && isFull && (shut || !canChoose) && <span className="text-muted-foreground">{t('Full')}</span>}
                    </li>
                );
            })}
        </ul>
    );
}
