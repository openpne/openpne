import { router, useForm } from '@inertiajs/react';
import { Lock, MapPin, Plus, X } from 'lucide-react';
import { type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { ColorSwatch } from '@/components/color-swatch';
import { useConfirm } from '@/components/confirm-dialog';
import { derivedIdentityColorName, IDENTITY_COLOR_NAMES, IDENTITY_COLORS, type IdentityColor } from '@/components/sections/identity-visual';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { CheckboxField, Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { Tip } from '@/components/ui/tooltip';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { addDays, daysBetween } from './days';
import { isOvernight, isWritten, moveStart, wholeDays, withTimes } from './span';
import { calendarPath, ENTRY_LIMITS, type Entry, type EntryDraft, type Place, type Repeat } from './types';
import { useWhen } from './when';

export type Shown = { kind: 'entry'; entry: Entry; day: string } | { kind: 'new'; draft: EntryDraft; groupId: Place; /** Said where the page is not of one group. */ groupName: string | null; onAdded: (day: string) => void } | FromMessage;

/** A talk message being put in the calendar: `onSave` rejects with SendFailed when the server refuses. */
interface FromMessage {
    kind: 'message';
    groupId: number;
    draft: EntryDraft;
    quote: string;
    onSave: (sent: Record<string, string>) => Promise<void>;
}

/** Where an entry stands now, of the days shown. */
export type Moved = Pick<Entry, 'start' | 'end' | 'days'>;

/** Every day of an entry, or the one of those it repeats on. */
type Editing = { id: number; day: string | null };

interface Props {
    shown: Shown | null;
    groupName: (id: number) => string;
    canWrite: (place: Place) => boolean;
    /** An edit put the entry on another day. */
    onMoved?: (entry: Moved | undefined, start: string) => void;
    onClose: () => void;
}

export function EntryDialog({ shown, groupName, canWrite, onMoved, onClose }: Props) {
    const t = useT();
    const [editing, setEditing] = useState<Editing | null>(null);
    const [unsaved, setUnsaved] = useState(false);
    const place = shown === null ? null : shown.kind === 'entry' ? shown.entry.groupId : shown.groupId;
    const placeColor = place === null ? null : derivedIdentityColorName(groupName(place));
    const close = () => {
        setEditing(null);
        onClose();
    };

    return (
        <Dialog open={shown !== null} onOpenChange={(open) => !open && close()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onOpenAutoFocus={focusDialogOnTouch}
                // A stray press beside the dialog must not cost what was written; the close button says it on purpose.
                onInteractOutside={(event) => unsaved && event.preventDefault()}
                onEscapeKeyDown={(event) => unsaved && event.preventDefault()}
            >
                {shown !== null &&
                    (shown.kind !== 'entry' || editing?.id === shown.entry.id ? (
                        <EntryForm shown={shown} placeColor={placeColor} onlyDay={editing?.day ?? null} onUnsaved={setUnsaved} onMoved={onMoved} onDone={close} />
                    ) : (
                        <EntryFacts entry={shown.entry} day={shown.day} groupName={shown.entry.groupId === null ? null : groupName(shown.entry.groupId)} canWrite={canWrite(shown.entry.groupId)} onEdit={(day) => setEditing({ id: shown.entry.id, day })} onDone={close} />
                    ))}
            </DialogContent>
        </Dialog>
    );
}

function EntryFacts({ entry, day, groupName, canWrite, onEdit, onDone }: { entry: Entry; day: string; groupName: string | null; canWrite: boolean; onEdit: (day: string | null) => void; onDone: () => void }) {
    const t = useT();
    const when = useWhen();
    const confirm = useConfirm();
    const name = (member: Entry['author']) => (member === null ? t('%Withdrawn_member%') : markedName(member.name, member.isAi, t));

    const destroy = async () => {
        if (await confirm({ title: entry.repeats === null ? t('Delete this entry?') : t('Delete this entry on every day it repeats on?'), description: entry.title, confirmLabel: t('Delete'), danger: true })) {
            router.post(`${calendarPath(entry.groupId)}/${entry.id}/delete`, {}, { preserveScroll: true, preserveState: true, onSuccess: onDone });
        }
    };
    const skip = async () => {
        if (await confirm({ title: t('Take :day out of the repeats?', { day: when.day(day) }), description: entry.title, confirmLabel: t('Skip this day'), danger: true })) {
            router.post(`${calendarPath(entry.groupId)}/${entry.id}/skip`, { day }, { preserveScroll: true, preserveState: true, onSuccess: onDone });
        }
    };

    return (
        <div className="space-y-4">
            <div className="space-y-1 pr-8">
                <DialogTitle asChild>
                    <Heading as="h2" variant="group">
                        {entry.title}
                    </Heading>
                </DialogTitle>
                <p>{when.whole({ ...entry, start: day, end: addDays(day, daysBetween(entry.start, entry.end)) })}</p>
                {entry.repeats !== null && (
                    <p className="text-sm text-muted-foreground">
                        {entry.until === null ? when.rhythm(entry.repeats, entry.start) : t(':rhythm, until :day', { rhythm: when.rhythm(entry.repeats, entry.start), day: when.day(entry.until) })}
                    </p>
                )}
            </div>
            {entry.place !== null && (
                <p className="flex gap-2 text-sm">
                    <MapPin className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-label={t('Place')} role="img" />
                    <span className="min-w-0 wrap-anywhere">{entry.place}</span>
                </p>
            )}
            {entry.note !== null && <p className="text-sm whitespace-pre-wrap wrap-anywhere">{entry.note}</p>}
            <div className="text-xs text-muted-foreground wrap-anywhere">
                {groupName === null ? (
                    <p className="flex items-center gap-1">
                        <Lock className="size-3.5 shrink-0" aria-hidden />
                        {t('Only you see this entry.')}
                    </p>
                ) : (
                    <>
                        <p>{groupName}</p>
                        <p>{t('Added by :name', { name: name(entry.author) })}</p>
                        {entry.editor !== null && <p>{t('Last changed by :name', { name: name(entry.editor) })}</p>}
                    </>
                )}
            </div>
            {canWrite && (
                <div className="flex flex-wrap gap-2 border-t border-border pt-4">
                    {entry.repeats !== null && (
                        <>
                            <Button variant="outline" size="sm" onClick={() => onEdit(day)}>
                                {t('Change this day')}
                            </Button>
                            <Button variant="outline" size="sm" onClick={skip}>
                                {t('Skip this day')}
                            </Button>
                        </>
                    )}
                    <Button variant="outline" size="sm" onClick={() => onEdit(null)}>
                        {entry.repeats === null ? t('Edit') : t('Change every day')}
                    </Button>
                    <Button variant="outline" size="sm" onClick={destroy}>
                        {entry.repeats === null ? t('Delete') : t('Delete every day')}
                    </Button>
                </div>
            )}
        </div>
    );
}

/** What an entry may do without: each is a button until it is asked for. */
const PARTS = ['repeats', 'place', 'note', 'color'] as const;
type Part = (typeof PARTS)[number];

const COLOR_LABELS: Record<IdentityColor, string> = { red: 'Red', orange: 'Orange', amber: 'Amber', green: 'Green', teal: 'Teal', blue: 'Blue', violet: 'Violet', pink: 'Pink' };

const RHYTHMS: Repeat[] = ['week', 'two_weeks', 'month_day', 'month_weekday', 'year'];

function EntryForm({ shown, placeColor, onlyDay, onUnsaved, onMoved, onDone }: { shown: Shown; /** What it is drawn in with none picked; null where that is none of those to pick from. */ placeColor: IdentityColor | null; onlyDay: string | null; onUnsaved: (unsaved: boolean) => void; onMoved?: (entry: Moved | undefined, start: string) => void; onDone: () => void }) {
    const t = useT();
    const when = useWhen();
    const entry = shown.kind === 'entry' ? shown.entry : shown.draft;
    const from: EntryDraft = onlyDay === null ? entry : { ...entry, start: onlyDay, end: addDays(onlyDay, daysBetween(entry.start, entry.end)), repeats: null, until: null };
    const form = useForm({
        title: from.title,
        start: from.start,
        end: from.end,
        time: from.time ?? '',
        endTime: from.endTime ?? '',
        place: from.place ?? '',
        note: from.note ?? '',
        repeats: from.repeats ?? (''),
        until: from.until ?? '',
        color: from.color ?? '',
    });

    const { isDirty } = form;
    const [opened, setOpened] = useState<Part[]>(() => PARTS.filter((part) => from[part] !== null));
    const [allDay, setAllDay] = useState(from.time === null);
    // The start last written in full: a field being typed in is empty in between, and the end is not to lose its distance.
    const started = useRef({ start: from.start, time: from.time ?? '' });
    const changeAllDay = (on: boolean) => {
        setAllDay(on);
        const { start, end } = form.data;
        const span = on ? wholeDays(form.data) : isWritten(start) && isWritten(end) ? withTimes(form.data, when.hourNow()) : form.data;
        form.setData((now) => ({ ...now, time: span.time, end: span.end, endTime: span.endTime }));
        started.current.time = span.time;
        form.clearErrors('time', 'endTime');
    };
    const changeStart = (to: { start: string } | { time: string }) => {
        const next = { ...started.current, ...to };
        if (!isWritten(next.start) || ('time' in to && to.time === '')) {
            form.setData((now) => ({ ...now, ...to }));

            return;
        }
        const { end, endTime } = moveStart({ ...form.data, ...started.current }, next);
        form.setData((now) => ({ ...now, ...to, end, endTime }));
        started.current = next;
    };
    // Emptied, the end takes the day it had only for the night along, and brings it back when it is written again.
    const overnight = useRef(false);
    const changeEndTime = (endTime: string) => {
        const { start, time, end } = form.data;
        if (endTime === '' && isOvernight(form.data)) {
            overnight.current = true;
            form.setData((now) => ({ ...now, endTime, end: start }));
        } else if (endTime !== '' && overnight.current) {
            overnight.current = false;
            form.setData((now) => ({ ...now, endTime, end: end === start && endTime <= time ? addDays(start, 1) : end }));
        } else {
            form.setData('endTime', endTime);
        }
    };
    const parts = useRef<HTMLDivElement>(null);
    const add = (part: Part) => {
        // At once, as a phone brings its keyboard up only for a focus given within the press.
        flushSync(() => {
            setOpened((now) => [...now, part]);
            if (part === 'repeats' && form.data.start !== '') {
                form.setData('repeats', 'week');
            }
        });
        const fields = [...(parts.current?.querySelectorAll<HTMLElement>(`[data-part="${part}"] :is(input, select, textarea)`) ?? [])];
        (fields.find((field) => field.matches(':checked')) ?? fields[0])?.focus();
    };
    const remove = (part: Part) => {
        const emptied: Partial<typeof form.data> = { repeats: { repeats: '' as const, until: '' }, place: { place: '' }, note: { note: '' }, color: { color: '' as const } }[part];
        flushSync(() => {
            setOpened((now) => now.filter((one) => one !== part));
            form.setData((now) => ({ ...now, ...emptied }));
            form.clearErrors(...(Object.keys(emptied) as (keyof typeof form.data)[]));
        });
        parts.current?.querySelector<HTMLElement>(`[data-add="${part}"]`)?.focus();
    };
    const has = (part: Part) => opened.includes(part);
    const names: Record<Part, string> = { repeats: t('Repeats'), place: t('Place'), note: t('Note'), color: t('Color') };
    const offered = PARTS.filter((part) => !has(part) && !(part === 'repeats' && onlyDay !== null));
    useUnsavedGuard(isDirty);
    useEffect(() => {
        onUnsaved(isDirty);

        return () => onUnsaved(false);
    }, [isDirty, onUnsaved]);

    const [saving, setSaving] = useState(false);
    // A slow answer may find this form closed and another open in its place.
    const gone = useRef(false);
    useEffect(() => {
        gone.current = false;

        return () => {
            gone.current = true;
        };
    }, []);
    const save = async (message: FromMessage) => {
        if (saving) {
            return;
        }
        setSaving(true);
        form.clearErrors();
        try {
            await message.onSave(form.data);
            if (!gone.current) {
                onDone();
            }
        } catch (failure) {
            const refused = failure instanceof SendFailed ? failure : null;
            if (refused?.loginEnded) {
                raiseHttpFailure(refused.status);
            } else {
                form.setError({ ...(Object.keys(refused?.errors ?? {}).length === 0 ? { title: t('Could not save. Try again.') } : refused!.errors) });
            }
            setSaving(false);
        }
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!allDay && form.data.time === '') {
            form.setError('time', t('Enter a start time, or tick "All day".'));

            return;
        }
        if (shown.kind === 'message') {
            void save(shown);

            return;
        }
        if (onlyDay !== null) {
            // Sent, it would put back what somebody has changed on every day since this form was opened.
            if (!isDirty) {
                onDone();

                return;
            }
            form.transform((data) => ({ ...data, day: onlyDay }));
        }
        form.post(shown.kind === 'entry' ? `${calendarPath(shown.entry.groupId)}/${shown.entry.id}/${onlyDay === null ? 'edit' : 'change-day'}` : calendarPath(shown.groupId), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                if (shown.kind === 'new') {
                    shown.onAdded(form.data.start);
                } else if (onlyDay !== null) {
                    onMoved?.({ start: form.data.start, end: form.data.end, days: [form.data.start] }, form.data.start);
                } else if (form.data.start !== shown.entry.start) {
                    onMoved?.((page.props.entries as Entry[] | undefined)?.find((one) => one.id === shown.entry.id), form.data.start);
                }
                onDone();
            },
        });
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <DialogTitle asChild>
                <Heading as="h2" variant="group" className="mr-8">
                    {shown.kind !== 'entry' ? t('Add an entry') : onlyDay === null ? t('Edit the entry') : t('Change :day only', { day: when.day(onlyDay) })}
                </Heading>
            </DialogTitle>
            {shown.kind === 'new' && shown.groupName !== null && <p className="text-sm text-muted-foreground wrap-anywhere">{shown.groupName}</p>}
            {shown.kind === 'message' && <p className="line-clamp-4 rounded-field bg-muted px-3 py-2 text-sm whitespace-pre-wrap wrap-anywhere">{shown.quote}</p>}
            <Field label={t('What is planned')} required error={form.errors.title}>
                <Input value={form.data.title} maxLength={ENTRY_LIMITS.title} onChange={(e) => form.setData('title', e.target.value)} />
            </Field>
            <div ref={parts} className="space-y-4">
                <div className="space-y-2">
                    <CheckboxField className="[&>label]:min-h-9" label={t('All day')} checked={allDay} onChange={(e) => changeAllDay(e.target.checked)} />
                    <WhenRow label={t('Start')}>
                        <Field error={form.errors.start} required className={DAY}>
                            <Input
                                type="date"
                                aria-label={t('First day')}
                                value={form.data.start}
                                onChange={(e) => changeStart({ start: e.target.value })}
                            />
                        </Field>
                        {!allDay && (
                            <Field error={form.errors.time} required className={TIME}>
                                <Input type="time" aria-label={t('Start time')} value={form.data.time} onChange={(e) => changeStart({ time: e.target.value })} />
                            </Field>
                        )}
                    </WhenRow>
                    <WhenRow label={t('End')}>
                        <Field error={form.errors.end} required className={DAY}>
                            <Input type="date" aria-label={t('Last day')} value={form.data.end} min={form.data.start} onChange={(e) => form.setData('end', e.target.value)} />
                        </Field>
                        {!allDay && (
                            <Field error={form.errors.endTime} className={TIME}>
                                <Input type="time" aria-label={t('End time (optional)')} emptiable={t('End time (optional)')} value={form.data.endTime} onChange={(e) => changeEndTime(e.target.value)} />
                            </Field>
                        )}
                    </WhenRow>
                </div>
                {onlyDay !== null && <p className="text-sm text-muted-foreground">{t('The other days stay as they are. This one leaves the repeats, and later changes to every day do not reach it.')}</p>}
                {onlyDay === null && has('repeats') && (
                    <Removable part="repeats" name={names.repeats} onRemove={remove}>
                        <div className="space-y-3">
                            <Field label={t('Repeats')} error={form.errors.repeats}>
                                <Select value={form.data.repeats} onChange={(e) => form.setData('repeats', e.target.value as Repeat | '')}>
                                    {form.data.repeats === '' && <option value="">{t('Does not repeat')}</option>}
                                    {/* Without a day there is nothing to name them by. */}
                                    {form.data.start !== '' &&
                                        RHYTHMS.map((one) => (
                                            <option key={one} value={one}>
                                                {when.rhythm(one, form.data.start)}
                                            </option>
                                        ))}
                                </Select>
                            </Field>
                            {form.data.repeats !== '' && (
                                <Field label={t('Repeats until (optional)')} error={form.errors.until}>
                                    <Input type="date" emptiable={t('Repeats until (optional)')} value={form.data.until} min={form.data.start} onChange={(e) => form.setData('until', e.target.value)} />
                                </Field>
                            )}
                        </div>
                    </Removable>
                )}
                {shown.kind === 'entry' && onlyDay === null && shown.entry.repeats !== null && <p className="text-sm text-muted-foreground">{t('What you change here changes on every day it repeats on, past ones too.')}</p>}
                {has('place') && (
                    <Removable part="place" name={names.place} onRemove={remove}>
                        <Field label={t('Place')} error={form.errors.place}>
                            <Input value={form.data.place} maxLength={ENTRY_LIMITS.place} onChange={(e) => form.setData('place', e.target.value)} />
                        </Field>
                    </Removable>
                )}
                {has('note') && (
                    <Removable part="note" name={names.note} onRemove={remove}>
                        <Field label={t('Note')} error={form.errors.note}>
                            <Textarea rows={3} value={form.data.note} maxLength={ENTRY_LIMITS.note} onChange={(e) => form.setData('note', e.target.value)} />
                        </Field>
                    </Removable>
                )}
                {has('color') && (
                    <Removable part="color" name={names.color} onRemove={remove}>
                        <fieldset>
                            <legend className="text-sm text-foreground">{names.color}</legend>
                            <div className="mt-2 grid max-w-52 grid-cols-4 gap-2 sm:max-w-sm sm:grid-cols-8">
                                {IDENTITY_COLOR_NAMES.map((name) => (
                                    <ColorSwatch
                                        key={name}
                                        name="color"
                                        className="aspect-square w-full"
                                        checked={(form.data.color || placeColor) === name}
                                        // That of its place goes on following the place.
                                        onSelect={() => form.setData('color', name === placeColor ? '' : name)}
                                        ariaLabel={t(COLOR_LABELS[name])}
                                        hex={IDENTITY_COLORS[name]}
                                    />
                                ))}
                            </div>
                            {form.errors.color && <p className="mt-1 text-xs text-destructive">{form.errors.color}</p>}
                        </fieldset>
                    </Removable>
                )}
                {offered.length > 0 && (
                    <div role="group" aria-label={t('Add details')} className="flex flex-wrap gap-2">
                        {offered.map((part) => (
                            <Button key={part} variant="outline" size="sm" shape="pill" data-add={part} onClick={() => add(part)}>
                                <Plus className="size-4" aria-hidden />
                                {names[part]}
                            </Button>
                        ))}
                    </div>
                )}
            </div>
            <Button type="submit" loading={form.processing || saving}>
                {shown.kind === 'entry' ? t('Save') : t('Add')}
            </Button>
        </form>
    );
}

/** Where a day and a time do not fit beside each other, as with large text, the time goes below. */
const DAY = 'min-w-0 flex-[1_1_8.375rem]';
// "03:00 PM" and its icon.
const TIME = 'min-w-0 flex-[1_1_7.875rem]';

function WhenRow({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-2">
            {/* Each field says which end it is of by its own name. */}
            <span className="flex min-h-11 w-8 shrink-0 items-center text-sm" aria-hidden>
                {label}
            </span>
            <div className="flex min-w-0 flex-1 flex-wrap items-start gap-2">{children}</div>
        </div>
    );
}

/** A part of the form that was asked for, with the way to be rid of it. */
function Removable({ part, name, onRemove, children }: { part: Part; name: string; onRemove: (part: Part) => void; children: ReactNode }) {
    const t = useT();

    return (
        <div data-part={part} className="relative min-w-0">
            {children}
            <Tip label={t('Remove :name', { name })}>
                <button type="button" onClick={() => onRemove(part)} className="absolute -top-2 -right-1.5 flex size-8 items-center justify-center rounded-full text-muted-foreground transition hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <X className="size-4" />
                </button>
            </Tip>
        </div>
    );
}
