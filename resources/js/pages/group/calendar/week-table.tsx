import { Check, Lock } from 'lucide-react';
import type { CSSProperties } from 'react';
import { useDateFormat } from '@/lib/use-date-format';
import { useT } from '@/lib/i18n';
import { pickReadableTextColor } from '@/lib/identity-mark';
import { cn } from '@/lib/utils';
import { lanes, onDay } from './days';
import type { Item } from './types';
import { useWhen } from './when';

const LINES = 3;
const WEEKDAYS = [0, 1, 2, 3, 4, 5, 6] as const;

const tone = (weekday: number): string | undefined => (weekday === 0 ? 'text-sunday' : weekday === 6 ? 'text-saturday' : undefined);

interface Props {
    weeks: string[][];
    /** `Y-m` where the table is of a month, whose neighbours' days are drawn back. */
    month: string | null;
    label: string;
    items: Item[];
    selected: string;
    today: string;
    onSelect: (day: string) => void;
}

/**
 * Each day is a button that brings its list up below. What a cell prints is cut, and the button's name says it in full.
 * A day with nothing on it says its date alone: a reader by ear looks for the others among some forty.
 */
export function WeekTable({ weeks, month, label, items, selected, today, onSelect }: Props) {
    const t = useT();
    const date = useDateFormat();
    const when = useWhen();

    return (
        <table className="w-full table-fixed border-collapse">
            <caption className="sr-only">{label}</caption>
            <thead>
                <tr>
                    {WEEKDAYS.map((weekday) => (
                        <th key={weekday} scope="col" abbr={date.weekday(weekday, 'long')} className={cn('pb-1 text-center text-xs font-normal', tone(weekday) ?? 'text-muted-foreground')}>
                            {date.weekday(weekday)}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody>
                {weeks.map((week) => {
                    const rows = lanes(week, items);

                    return (
                        <tr key={week[0]} className="border-t border-border">
                            {week.map((day, at) => {
                                const here = onDay(items, day);
                                const hidden = rows.slice(LINES).filter((row) => row[at] !== null).length;
                                const out = month === null ? day < today : day.slice(0, 7) !== month;
                                const name = [month === null ? when.day(day) : date.civilDayUnder(day, month.slice(0, 4)), day === today && t('Today'), ...here.map((item) => [item.time, item.title, item.part === 'in' && t('(taking part)'), item.part === 'waiting' && t('(waiting list)'), item.groupId === null && t('(only you)')].filter(Boolean).join(' '))];

                                return (
                                    // The height lets the button fill the cell.
                                    <td key={day} className="h-px p-0 align-top">
                                        <button
                                            type="button"
                                            data-day={day}
                                            aria-pressed={day === selected || undefined}
                                            aria-label={name.filter(Boolean).join(', ')}
                                            // The table may have moved under the second press of a double one.
                                            onClick={(e) => e.detail < 2 && onSelect(day)}
                                            className={cn(
                                                'flex h-full w-full flex-col items-stretch pt-1 pb-1.5 transition-colors hover:bg-muted/50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                                                rows.length === 0 ? 'min-h-11' : 'min-h-17 sm:min-h-24',
                                                day === selected && 'bg-tint/10',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'mx-auto mb-0.5 flex h-6 min-w-6 items-center justify-center rounded-full px-0.5 text-sm tabular-nums',
                                                    out ? 'text-muted-foreground' : tone(at),
                                                    day === today && 'bg-foreground text-background',
                                                )}
                                            >
                                                {/* Without a month over the table, the first of one says which it begins. */}
                                                {month === null && day.endsWith('-01') ? `${Number(day.slice(5, 7))}/1` : Number(day.slice(8))}
                                            </span>
                                            {rows.slice(0, LINES).map((row, line) => (
                                                <Bar key={line} item={row[at] ?? null} week={week} at={at} faded={out && day !== selected} />
                                            ))}
                                            {hidden > 0 && <span className="text-2xs leading-4 text-muted-foreground">+{hidden}</span>}
                                        </button>
                                    </td>
                                );
                            })}
                        </tr>
                    );
                })}
            </tbody>
        </table>
    );
}

/** One day's part of a line. The first part of a run prints the title, over all the days the run has in this week. */
function Bar({ item, week, at, faded }: { item: Item | null; week: string[]; at: number; faded: boolean }) {
    if (item === null) {
        return <span className="mb-0.5 h-4 sm:h-5" />;
    }

    // What fills its days is filled, what has its hour in one is pale. A run is never drawn back: its title goes on over days that are not.
    const filled = item.end !== item.start || (item.time === null && !faded);
    const first = item.start === week[at] || at === 0;
    const days = week.slice(at).filter((day) => day <= item.end).length;

    return (
        <span
            style={{ '--entry': item.color } as CSSProperties}
            className={cn(
                // Without its color it would be one with its neighbors.
                'relative mb-0.5 block forced-color-adjust-none h-4 text-left text-2xs leading-4 whitespace-nowrap sm:h-5 sm:text-xs sm:leading-5',
                filled && ['bg-(--entry)', pickReadableTextColor(item.color)],
                !filled && !faded && 'bg-(--entry)/24 dark:bg-(--entry)/50',
                !filled && faded && 'bg-(--entry)/12 text-muted-foreground dark:bg-(--entry)/25',
                first && 'ml-0.5 rounded-l-sm',
                item.end === week[at] && 'mr-0.5 rounded-r-sm',
            )}
        >
            {first && (
                <span className="pointer-events-none absolute inset-y-0 left-0.5 z-10 w-[calc(var(--days)*100%-0.125rem)] overflow-hidden" style={{ '--days': days } as CSSProperties}>
                    {item.groupId === null && <Lock className="mr-0.5 mb-0.5 inline size-2.5 sm:size-3" strokeWidth={2.5} aria-hidden />}
                    {item.part === 'in' && <Check className="mr-px mb-px inline size-2.5 sm:size-3" strokeWidth={3.5} aria-hidden />}
                    {item.title}
                </span>
            )}
        </span>
    );
}
