import { Head, router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { MonthGridBody } from '@/components/month-grid';
import { MonthNameButton } from '@/components/month-name-button';
import { PageTabs } from '@/components/page-tabs';
import { derivedIdentityColor } from '@/components/sections/identity-visual';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { List, Panel } from '@/components/ui/surface';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { everyMonth } from '@/lib/month-grid';
import { useDateFormat } from '@/lib/use-date-format';
import { useSiteDay } from '@/lib/use-site-day';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { addDays, addMonths, daysBetween, itemsOf, onDay, weeksBetween } from './days';
import { EntryDialog, type Moved, type Shown } from './entry-dialog';
import { ItemRow } from './item-row';
import { QuickAdd } from './quick-add';
import { calendarPath, type CalendarEvent, type CalendarGroup, type CalendarWindow, type Entry, type Item, type Place } from './types';
import { WeekTable } from './week-table';
import { useWhen } from './when';

interface Props extends PageProps {
    /** null on the calendar of every group the member is in. */
    group: { id: number; name: string } | null;
    groups: CalendarGroup[];
    /** On the calendar of every group: whether the member may add entries of their own. */
    canKeepOwn: boolean;
    window: CalendarWindow;
    entries: Entry[];
    events: CalendarEvent[];
    /** The year of the first thing planned, but for what comes back every year; null with none. */
    firstYear: number | null;
    /** There are more in these weeks than the page was handed. */
    cut: boolean;
    /** The entry the member just added. */
    added: Entry | null;
}

/** See docs/internals/group-calendar.md. */
export default function GroupCalendar() {
    const t = useT();
    const date = useDateFormat();
    const when = useWhen();
    const { group, groups, canKeepOwn, window: shownWeeks, entries, events, firstYear, cut, added, timezone } = usePage<Props>().props;
    useSiteDay(timezone);
    const today = date.siteDay(new Date().toISOString())!;
    const { from, to, month } = shownWeeks;
    const [picked, setPicked] = useState(shownWeeks.day ?? today);
    const [shown, setShown] = useState<Shown | null>(null);
    // The day's list stands under the table, often below the fold, where a press would seem to do nothing.
    const heading = useRef<HTMLDivElement>(null);
    const grid = useId();
    const [choosing, setChoosing] = useState(false);
    const [revealed, setRevealed] = useState(0);
    // Before the heading, which has the last word where both do not fit.
    const notice = useRef<HTMLParagraphElement>(null);
    useEffect(() => {
        notice.current?.scrollIntoView?.({ block: 'nearest' });
    }, [added?.id]);
    useEffect(() => {
        if (revealed > 0) {
            heading.current?.scrollIntoView?.({ block: 'nearest' });
        }
    }, [revealed]);
    // The month of an entry that is on its way. Who goes on to another day or line stays, or that line would go to the entry's day.
    const following = useRef<{ cancel: () => void } | null>(null);
    const stay = () => following.current?.cancel();
    const reveal = (day: string) => {
        setPicked(day);
        setRevealed((n) => n + 1);
    };

    const groupName = (id: number) => groups.find((one) => one.id === id)?.name ?? '';
    const items = itemsOf(entries, events, (id) => derivedIdentityColor(groupName(id)));
    const selected = picked >= from && picked <= to ? picked : (month === null ? today : `${month}-01`);
    const here = onDay(items, selected);
    const writable = groups.filter((one) => one.canWrite);
    const canAdd = canKeepOwn || writable.length > 0;
    const placeName = (place: Place) => (place === null ? t('An entry only you see') : groupName(place));
    const span = date.civilDaySpan(from, to);
    const label = month === null ? t(':from to :to', span) : date.civilMonth(Number(month.slice(0, 4)), Number(month.slice(5)));
    const path = calendarPath(group?.id ?? null);
    const shownMonth = month === null ? null : { year: Number(month.slice(0, 4)), month: Number(month.slice(5)) };
    const thisYear = Number(today.slice(0, 4));
    const name = useRef<HTMLButtonElement>(null);
    /** Turned to as by the steps beside the name, so that a line being written stays. */
    const jump = {
        only: ['window', 'entries', 'events', 'cut', 'added'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onSuccess: ({ props }: { props: PageProps }) => {
            const to = (props as Props).window.month;
            setPicked(to === null || to === today.slice(0, 7) ? today : `${to}-01`);
            setChoosing(false);
            // The pressed month goes with the grid, often from far below.
            name.current?.focus();
        },
    };
    const months = () =>
        everyMonth(
            Math.min(firstYear ?? thisYear, thisYear, shownMonth?.year ?? thisYear),
            Math.max(thisYear + 1, shownMonth?.year ?? thisYear),
            (y, m) => `${path}?month=${y}-${String(m).padStart(2, '0')}`,
        );

    const show = (next: string | null, day: string, keepsAdded = false) =>
        router.get(path, next === null ? {} : { month: next }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['window', 'entries', 'events', 'cut', ...(keepsAdded ? [] : ['added'])],
            onCancelToken: (token) => {
                following.current = keepsAdded ? token : null;
            },
            onFinish: () => {
                following.current = null;
            },
            onSuccess: () => (keepsAdded ? reveal(day) : setPicked(day)),
        });
    /** To an entry just added or moved, in its month where the weeks shown do not reach it. */
    const goTo = (day: string) => (day >= from && day <= to ? reveal(day) : show(day.slice(0, 7), day, true));
    /** One that still stands on the open day, or among the weeks shown, is not left for the day it begins on: a repeat may have begun long ago. */
    const goToMoved = (moved: Moved | undefined, start: string) => {
        const more = moved === undefined ? 0 : daysBetween(moved.start, moved.end);
        const runs = (moved?.days ?? []).map((day) => ({ first: day < from ? from : day, last: addDays(day, more) })).filter(({ first, last }) => last >= from && first <= to);
        if (!runs.some(({ first, last }) => first <= selected && selected <= last)) {
            goTo((runs.find(({ first }) => first > selected) ?? runs.at(-1))?.first ?? start);
        }
    };
    const turn = (n: number) => {
        // From the weeks ahead, back is this month whole and on is the next one.
        const next = month === null ? addMonths(today.slice(0, 7), Math.max(n, 0)) : addMonths(month, n);
        show(next, next === today.slice(0, 7) ? today : `${next}-01`);
    };
    const open = (item: Item) => item.entry !== null && setShown({ kind: 'entry', entry: item.entry, day: item.start });

    return (
        <>
            <Head title={group === null ? t('Calendar') : `${t('Calendar')} - ${group.name}`} />
            {group !== null && (
                <PageTabs
                    ariaLabel={t('Calendar')}
                    items={[
                        { href: path, label: group.name, active: true },
                        { href: '/calendar', label: t('All calendars'), active: false },
                    ]}
                />
            )}
            <Panel flush>
                <div className="flex flex-wrap items-center px-2 py-2">
                    <div className="flex min-w-0 items-center">
                        <Tip label={t('Previous month')}>
                            <Button variant="ghost" size="icon" onClick={() => turn(-1)}>
                                <ChevronLeft className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                        <Heading as="h2" variant="minor" className="break-keep text-center">
                            <MonthNameButton ref={name} open={choosing} controls={grid} onPress={() => setChoosing(!choosing)}>
                                <span aria-live="polite">{label}</span>
                            </MonthNameButton>
                        </Heading>
                        <Tip label={t('Next month')}>
                            <Button variant="ghost" size="icon" onClick={() => turn(1)}>
                                <ChevronRight className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    </div>
                    <Button variant="outline" size="sm" className="mr-1 ml-auto shrink-0" onClick={() => show(null, today)}>
                        {t('Today')}
                    </Button>
                </div>
                {choosing && (
                    <div id={grid} className="border-y border-border px-4 py-4 sm:px-5">
                        <MonthGridBody rows={months()} selected={shownMonth} bucket={() => 1} countPhrase={String} visit={jump} />
                    </div>
                )}
                <WeekTable weeks={weeksBetween(from, to)} month={month} label={label} items={items} selected={selected} today={today} onSelect={(day) => {
                    stay();
                    reveal(day);
                }} />
                {cut && <p className="border-t border-border px-4 py-3 text-sm text-muted-foreground sm:px-5">{t('There is more here than fits. Later days may be missing some.')}</p>}
            </Panel>
            <section aria-labelledby="calendar-day" className="mt-6">
                <div className="mb-2 px-1">
                    <Heading as="h2" variant="section" id="calendar-day" ref={heading} className="scroll-mb-above-foot-32">
                        {when.day(selected)}
                        {selected === today && <span className="ml-2 text-sm font-normal text-muted-foreground">{t('Today')}</span>}
                    </Heading>
                </div>
                <Panel flush>
                    {here.length > 0 && (
                        <List>
                            {here.map((item) => (
                                <li key={item.key}>
                                    <ItemRow item={item} day={selected} groupName={group === null && item.groupId !== null ? groupName(item.groupId) : undefined} onOpen={open} />
                                </li>
                            ))}
                        </List>
                    )}
                    {here.length === 0 && !canAdd && <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('Nothing planned')}</p>}
                    {(canAdd || added !== null) && (
                        <div className={cn('space-y-2 px-4 py-4 sm:px-5', here.length > 0 && 'border-t border-border')}>
                            {canAdd && <QuickAdd groups={writable} canKeepOwn={canKeepOwn} day={selected} today={today} onWrite={stay} onAdded={goTo} onDetails={(draft, groupId, onAdded) => setShown({ kind: 'new', draft, groupId, groupName: group === null ? placeName(groupId) : null, onAdded })} />}
                            {added !== null && (
                                <p role="status" ref={notice} className="scroll-mb-above-foot-4 flex flex-wrap items-center gap-x-3 text-sm">
                                    <span className="min-w-0 wrap-anywhere">{t('Added ":title" on :when.', { title: added.title, when: [when.whole(added), added.repeats !== null && when.rhythm(added.repeats, added.start)].filter(Boolean).join(' ') })}</span>
                                    <button
                                        type="button"
                                        className="min-h-9 text-link hover:underline"
                                        onClick={() => router.post(`${calendarPath(added.groupId)}/${added.id}/delete`, {}, { preserveScroll: true, preserveState: true })}
                                    >
                                        {t('Undo')}
                                    </button>
                                </p>
                            )}
                        </div>
                    )}
                </Panel>
            </section>
            <EntryDialog shown={shown} groupName={groupName} canWrite={(place) => (place === null ? canKeepOwn : groups.some((one) => one.id === place && one.canWrite))} onMoved={goToMoved} onClose={() => setShown(null)} />
        </>
    );
}
