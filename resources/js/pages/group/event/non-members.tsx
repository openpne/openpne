import { router, useForm } from '@inertiajs/react';
import { type FormEvent, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { headcountPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { EventSlot, NonMembers } from '@/pages/community/types';

/** EventNonMembers::NAME_MAX. */
const NAME_MAX = 100;

const hasRoom = (slot: EventSlot) => slot.capacity === null || slot.participantCount < slot.capacity;

/** Those the organizer signed up: by name for who may edit the event, and for everybody else how many. */
export function NonMembersPanel({ eventId, slots, of: { count, people } }: { eventId: number; slots: EventSlot[]; of: NonMembers }) {
    const t = useT();

    if (people !== null) {
        return <Names eventId={eventId} slots={slots} people={people} />;
    }

    return count === 0 ? null : (
        <Panel title={t('People without an account (:count)', { count })}>
            <p className="text-sm text-muted-foreground">{t('Signed up by the organizer.')}</p>
        </Panel>
    );
}

function Names({ eventId, slots, people }: { eventId: number; slots: EventSlot[]; people: NonNullable<NonMembers['people']> }) {
    const t = useT();
    const name = useRef<HTMLInputElement>(null);
    const [removing, setRemoving] = useState<number | null>(null);
    const slotField = useRef<HTMLSelectElement>(null);
    const form = useForm({ name: '', slot_id: '' });
    // Not kept in the form until it is chosen: the slots can change while the page is open.
    const slot = slots.find(({ id }) => String(id) === form.data.slot_id) ?? slots.find(hasRoom) ?? slots[0];
    form.transform((data) => ({ ...data, slot_id: slot?.id ?? null }));

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/events/${eventId}/non-members`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('name');
                name.current?.focus();
            },
        });
    };
    const remove = (id: number) =>
        router.post(`/events/${eventId}/non-members/${id}/delete`, {}, {
            preserveScroll: true,
            onStart: () => setRemoving(id),
            onFinish: () => {
                setRemoving(null);
                name.current?.focus({ preventScroll: true });
            },
        });
    const slotName = (id: number | null) => slots.find((slot) => slot.id === id)?.name;

    return (
        <Panel flush title={t('People without an account (:count)', { count: people.length })}>
            {people.length > 0 && (
                <List>
                    {people.map((person) => (
                        <ListRow key={person.id}>
                            <span className="min-w-0 flex-1 text-sm wrap-anywhere">
                                {person.name}
                                {slots.length > 0 && <span className="block text-xs text-muted-foreground">{slotName(person.slotId) ?? t('No slot chosen')}</span>}
                            </span>
                            {slots.length > 0 && person.slotId === null && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="shrink-0"
                                    aria-label={t('Choose a slot for :name', { name: person.name })}
                                    onClick={() => {
                                        form.setData('name', person.name);
                                        slotField.current?.focus();
                                    }}
                                >
                                    {t('Choose a slot')}
                                </Button>
                            )}
                            <Button variant="ghost" size="sm" className="shrink-0" aria-label={t('Take :name off the list', { name: person.name })} loading={removing === person.id} disabled={removing !== null || form.processing} onClick={() => remove(person.id)}>
                                {t('Take off')}
                            </Button>
                        </ListRow>
                    ))}
                </List>
            )}
            <form id="add-non-member" onSubmit={add} className={cn('space-y-3 px-4 py-4 sm:px-5', people.length > 0 && 'border-t border-border')}>
                {slots.length > 0 && (
                    <Field label={t('Slot')} htmlFor="non_member_slot">
                        <Select ref={slotField} id="non_member_slot" value={slot?.id} onChange={(e) => form.setData('slot_id', e.target.value)}>
                            {slots.map((slot) => (
                                <option key={slot.id} value={slot.id}>
                                    {slot.name}: {headcountPhrase(t, slot.participantCount, slot.capacity)}
                                </option>
                            ))}
                        </Select>
                    </Field>
                )}
                <div className="flex items-start gap-2">
                    <Field label={t('Name of the person to add')} htmlFor="non_member_name" error={form.errors.name} className="min-w-0 flex-1">
                        <Input ref={name} id="non_member_name" type="text" autoComplete="off" required maxLength={NAME_MAX} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    </Field>
                    <Button type="submit" className="mt-6 shrink-0" loading={form.processing} disabled={removing !== null}>
                        {t('Add')}
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">{t('Only those who can edit this event see the names. Others see how many there are.')}</p>
            </form>
        </Panel>
    );
}
