import { router, useForm } from '@inertiajs/react';
import { Lock, MapPin } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { addDays, daysBetween } from './days';
import { calendarPath, type Entry, type EntryDraft, type Place, type Repeat } from './types';
import { useWhen } from './when';

export type Shown = { kind: 'entry'; entry: Entry; day: string } | { kind: 'new'; draft: EntryDraft; groupId: Place; /** Said where the page is not of one group. */ groupName: string | null; onAdded: (day: string) => void } | FromMessage;

/** A talk message being put in the calendar: `onSave` rejects with SendFailed when the server refuses. */
interface FromMessage {
    kind: 'message';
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
                        <EntryForm shown={shown} onlyDay={editing?.day ?? null} onUnsaved={setUnsaved} onMoved={onMoved} onDone={close} />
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

const RHYTHMS: Repeat[] = ['week', 'two_weeks', 'month_day', 'month_weekday', 'year'];

function EntryForm({ shown, onlyDay, onUnsaved, onMoved, onDone }: { shown: Shown; onlyDay: string | null; onUnsaved: (unsaved: boolean) => void; onMoved?: (entry: Moved | undefined, start: string) => void; onDone: () => void }) {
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
    });

    const { isDirty } = form;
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
                <Input value={form.data.title} maxLength={200} onChange={(e) => form.setData('title', e.target.value)} />
            </Field>
            {/* Two beside each other where a date and its icon fit, which also hangs on the size of the text; never three. */}
            <div className="grid grid-cols-[repeat(auto-fit,minmax(max(9.125rem,34%),1fr))] items-start gap-3">
                <Field label={t('Date')} required error={form.errors.start} className="min-w-0">
                    <Input
                        type="date"
                        value={form.data.start}
                        // The last day goes along, so that one day stays one day.
                        onChange={(e) => form.setData((now) => ({ ...now, start: e.target.value, end: now.end === now.start || now.end < e.target.value ? e.target.value : now.end }))}
                    />
                </Field>
                <Field label={t('Last day')} required error={form.errors.end} className="min-w-0">
                    <Input type="date" value={form.data.end} min={form.data.start} onChange={(e) => form.setData('end', e.target.value)} />
                </Field>
                <Field label={t('Start time (optional)')} error={form.errors.time} className="min-w-0">
                    <Input type="time" value={form.data.time} onChange={(e) => form.setData((now) => ({ ...now, time: e.target.value, endTime: e.target.value === '' ? '' : now.endTime }))} />
                </Field>
                <Field label={t('End time (optional)')} error={form.errors.endTime} className="min-w-0">
                    <Input type="time" value={form.data.endTime} disabled={form.data.time === ''} onChange={(e) => form.setData('endTime', e.target.value)} />
                </Field>
            </div>
            {onlyDay !== null ? (
                <p className="text-sm text-muted-foreground">{t('The other days stay as they are. This one leaves the repeats, and later changes to every day do not reach it.')}</p>
            ) : (
                <div className="space-y-3">
                    <Field label={t('Repeats')} error={form.errors.repeats}>
                        <Select value={form.data.repeats} onChange={(e) => form.setData('repeats', e.target.value as Repeat | '')}>
                            <option value="">{t('Does not repeat')}</option>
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
                            <Input type="date" value={form.data.until} min={form.data.start} onChange={(e) => form.setData('until', e.target.value)} />
                        </Field>
                    )}
                    {shown.kind === 'entry' && shown.entry.repeats !== null && <p className="text-sm text-muted-foreground">{t('What you change here changes on every day it repeats on, past ones too.')}</p>}
                </div>
            )}
            <Field label={t('Place (optional)')} error={form.errors.place}>
                <Input value={form.data.place} maxLength={200} onChange={(e) => form.setData('place', e.target.value)} />
            </Field>
            <Field label={t('Note (optional)')} error={form.errors.note}>
                <Textarea rows={3} value={form.data.note} maxLength={2000} onChange={(e) => form.setData('note', e.target.value)} />
            </Field>
            <Button type="submit" loading={form.processing || saving}>
                {shown.kind === 'entry' ? t('Save') : t('Add')}
            </Button>
        </form>
    );
}
