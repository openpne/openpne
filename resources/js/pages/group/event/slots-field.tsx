import { Plus, X } from 'lucide-react';
import { useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';

export interface SlotDraft {
    /** Null for one the event does not have yet. */
    id: number | null;
    name: string;
    capacity: string;
}

/** EventSlots::MAX and NAME_MAX. */
const MAX_SLOTS = 50;
const NAME_MAX = 100;

export function SlotsField({ slots, onChange, errors, someoneIsIn }: { slots: SlotDraft[]; onChange: (slots: SlotDraft[]) => void; errors: Partial<Record<string, string>>; someoneIsIn: boolean }) {
    const t = useT();
    const list = useRef<HTMLFieldSetElement>(null);
    // By its own number, so that taking a row out leaves the others' fields as they are.
    const next = useRef(slots.length);
    const keys = useRef(slots.map((_, index) => index));

    const focusName = (index: number) => requestAnimationFrame(() => (list.current?.querySelectorAll<HTMLElement>('[data-slot-name]')[index] ?? list.current?.querySelector<HTMLElement>('[data-add-slot]'))?.focus());
    const change = (index: number, part: Partial<SlotDraft>) => onChange(slots.map((slot, at) => (at === index ? { ...slot, ...part } : slot)));
    const add = () => {
        keys.current = [...keys.current, next.current++];
        onChange([...slots, { id: null, name: '', capacity: '' }]);
        focusName(slots.length);
    };
    const remove = (index: number) => {
        keys.current = keys.current.filter((_, at) => at !== index);
        onChange(slots.filter((_, at) => at !== index));
        focusName(Math.max(0, index - 1));
    };

    return (
        <fieldset ref={list} className="space-y-3">
            <legend className="text-sm">{t('Slots, such as jobs or times (optional)')}</legend>
            <p className="text-xs text-muted-foreground">
                {t('Each takes its own number of people, and a member takes part in one of them.')} {t('Without a capacity anyone can join.')}
                {someoneIsIn && ` ${t('Those taking part already stay in the event and choose a slot themselves.')}`}
            </p>
            {errors.slots && (
                <p role="alert" className="text-xs text-destructive">
                    {errors.slots}
                </p>
            )}
            {slots.map((slot, index) => (
                <div key={keys.current[index]} className="flex items-start gap-2">
                    <Field label={t('Slot name')} htmlFor={`slot_${index}_name`} error={errors[`slots.${index}.name`]} className="min-w-0 flex-1">
                        <Input id={`slot_${index}_name`} data-slot-name type="text" required maxLength={NAME_MAX} value={slot.name} onChange={(e) => change(index, { name: e.target.value })} />
                    </Field>
                    <Field label={t('Capacity')} htmlFor={`slot_${index}_capacity`} error={errors[`slots.${index}.capacity`]} className="w-20 shrink-0">
                        <Input id={`slot_${index}_capacity`} type="number" min={0} value={slot.capacity} onChange={(e) => change(index, { capacity: e.target.value })} />
                    </Field>
                    <Tip label={t('Remove this slot')}>
                        <Button variant="ghost" size="icon" tone="muted" className="mt-6 shrink-0" onClick={() => remove(index)}>
                            <X className="size-4" aria-hidden />
                        </Button>
                    </Tip>
                </div>
            ))}
            {slots.length < MAX_SLOTS && (
                <Button data-add-slot variant="outline" onClick={add}>
                    <Plus className="size-4" aria-hidden />
                    {t('Add a slot')}
                </Button>
            )}
        </fieldset>
    );
}
