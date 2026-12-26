import { router } from '@inertiajs/react';
import { type FormEvent, useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { addDays } from './days';
import { readLine } from './read-line';
import type { CalendarGroup, EntryDraft } from './types';
import { useWhen } from './when';

interface Props {
    /** Those the member may write in: a choice of one is not shown. */
    groups: CalendarGroup[];
    /** The day the entry goes to unless the line names another. */
    day: string;
    today: string;
    /** `onAdded` is called once the entry is made: until then the line stays. */
    onDetails: (draft: EntryDraft, groupId: number, onAdded: () => void) => void;
}

/** One line for the time and what is planned. What was read out of it is said before it is sent. */
export function QuickAdd({ groups, day, today, onDetails }: Props) {
    const t = useT();
    const when = useWhen();
    const id = useId();
    const [line, setLine] = useState('');
    const [chosen, setChosen] = useState(groups[0]!.id);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const into = groups.some((group) => group.id === chosen) ? chosen : groups[0]!.id;
    const read = readLine(line, today);
    const start = read.start ?? day;
    const draft: EntryDraft = { title: read.title, start, end: read.end ?? (read.overnight ? addDays(start, 1) : start), time: read.time, endTime: read.endTime, place: null, note: null, repeats: read.repeats, until: null };
    // The next line may be under way by the time the answer comes.
    const sent = () => setLine((now) => (now === line ? '' : now));
    useUnsavedGuard(line.trim() !== '');
    const named = read.title !== '';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!named || sending) {
            return;
        }
        router.post(`/groups/${into}/calendar`, { ...draft }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setSending(true);
                setError(null);
            },
            onSuccess: sent,
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
            onFinish: () => setSending(false),
        });
    };

    return (
        <form onSubmit={submit} className="space-y-2">
            <div className="flex gap-2">
                <Input
                    value={line}
                    onChange={(e) => setLine(e.target.value)}
                    aria-label={t('What is planned on :day', { day: when.day(day) })}
                    aria-describedby={`${id}-read`}
                    aria-invalid={error !== null || undefined}
                    placeholder={t('e.g. 19:00 Practice')}
                    maxLength={240}
                    autoComplete="off"
                    enterKeyHint="done"
                    className="min-w-0 flex-1"
                />
                <Button type="submit" disabled={!named} loading={sending}>
                    {t('Add')}
                </Button>
            </div>
            {groups.length > 1 && (
                <label className="flex items-center gap-2 text-sm text-muted-foreground">
                    <span className="shrink-0">{t('Add it to')}</span>
                    <Select size="compact" className="w-auto min-w-0 max-w-full" value={into} onChange={(e) => setChosen(Number(e.target.value))}>
                        {groups.map((group) => (
                            <option key={group.id} value={group.id}>
                                {group.name}
                            </option>
                        ))}
                    </Select>
                </label>
            )}
            <div id={`${id}-read`} aria-live="polite" className="text-sm empty:hidden">
                {line.trim() !== '' && (
                    <span>
                        {[when.whole(draft), draft.repeats !== null && when.rhythm(draft.repeats, start)].filter(Boolean).join(' ')} <span className="wrap-anywhere">{named ? read.title : <span className="text-muted-foreground">{t('Enter what is planned.')}</span>}</span>
                    </span>
                )}
            </div>
            {error !== null && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
            <button
                type="button"
                className="min-h-9 text-sm text-link hover:underline"
                onClick={() => {
                    onDetails(draft, into, sent);
                }}
            >
                {t('Add a place, a note, more days or repeats')}
            </button>
        </form>
    );
}
