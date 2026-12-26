import { Link, router, usePage } from '@inertiajs/react';
import { type FormEvent, useEffect, useId, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { addDays } from './days';
import { readLine } from './read-line';
import type { PageProps } from '@/types';
import type { CalendarGroup, EntryDraft } from './types';
import { useWhen } from './when';

interface Props {
    /** Those the member may write in: a choice of one is not shown. */
    groups: CalendarGroup[];
    /** The day the entry goes to unless the line names another. */
    day: string;
    today: string;
    onWrite: () => void;
    onAdded: (day: string) => void;
    /** The last is called once the entry is made: until then the line stays. */
    onDetails: (draft: EntryDraft, groupId: number, onAdded: (day: string) => void) => void;
}

/** One line for the time and what is planned. What was read out of it is said before it is sent. */
export function QuickAdd({ groups, day, today, onWrite, onAdded, onDetails }: Props) {
    const t = useT();
    const when = useWhen();
    const id = useId();
    const [line, setLine] = useState('');
    const [chosen, setChosen] = useState<number | null>(null);
    const [groupMissing, setGroupMissing] = useState(false);
    const choice = useRef<HTMLSelectElement>(null);
    const { enabledFeatures } = usePage<PageProps>().props;
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Of several none is taken for granted: a family's plan would go to a club unseen.
    const into = groups.length === 1 ? groups[0]!.id : (groups.find((group) => group.id === chosen)?.id ?? null);
    const read = readLine(line, today);
    const start = read.start ?? day;
    const draft: EntryDraft = { title: read.title, start, end: read.end ?? (read.overnight ? addDays(start, 1) : start), time: read.time, endTime: read.endTime, place: null, note: null, repeats: read.repeats, until: null };
    const latest = useRef({ line, day });
    useEffect(() => {
        latest.current = { line, day };
    });
    // The next line may be under way by the time the answer comes.
    const sent = (on: string) => {
        setLine((now) => (now === line ? '' : now));
        // Under way by then on another line or day, the member is not taken from it: it would go to this one.
        if (latest.current.line === line && latest.current.day === day) {
            onAdded(on);
        }
    };
    const askForGroup = () => {
        setGroupMissing(true);
        choice.current?.focus();
    };
    useUnsavedGuard(line.trim() !== '');
    const named = read.title !== '';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!named || sending) {
            return;
        }
        if (into === null) {
            askForGroup();

            return;
        }
        router.post(`/groups/${into}/calendar`, { ...draft }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setSending(true);
                setError(null);
            },
            onSuccess: () => sent(start),
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
            onFinish: () => setSending(false),
        });
    };

    return (
        <form onSubmit={submit} className="space-y-2">
            <div className="flex gap-2">
                <Input
                    value={line}
                    onChange={(e) => {
                        onWrite();
                        setLine(e.target.value);
                    }}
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
                    <Select
                        ref={choice}
                        size="compact"
                        className="w-auto min-w-0 max-w-full"
                        value={into ?? ''}
                        onChange={(e) => {
                            setChosen(Number(e.target.value));
                            setGroupMissing(false);
                        }}
                        aria-invalid={groupMissing || undefined}
                        aria-describedby={groupMissing ? `${id}-group` : undefined}
                    >
                        {into === null && <option value="">{t('Choose a %community%')}</option>}
                        {groups.map((group) => (
                            <option key={group.id} value={group.id}>
                                {group.name}
                            </option>
                        ))}
                    </Select>
                </label>
            )}
            {groupMissing && (
                <p role="alert" id={`${id}-group`} className="text-xs text-destructive">
                    {t('Choose the %community% to add it to.')}
                </p>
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
                onClick={() => (into === null ? askForGroup() : onDetails(draft, into, sent))}
            >
                {t('Add a place, a note, more days or repeats')}
            </button>
            {/* Not beside a line half written, which the page would ask about on the way out. */}
            {enabledFeatures.groupEvent && into !== null && line.trim() === '' && day >= today && (
                <Link href={`/groups/${into}/events/new?open_date=${day}`} className="flex min-h-9 w-fit items-center text-sm text-link hover:underline">
                    {t('Create an event to gather people who take part')}
                </Link>
            )}
        </form>
    );
}
