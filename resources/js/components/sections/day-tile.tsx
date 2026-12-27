import { SiteZone } from '@/components/timestamp';
import { useDateFormat } from '@/lib/use-date-format';

/** Past this many days the month and the day alone could be taken for those of another year: a list can hold both the past and what is to come. */
const FAR = 90;

/** A civil day (`Y-m-d`) at the head of a row. Drawn for the eye: the row says the day in words with a {@link DayInWords}. */
export function DayTile({ value }: { value: string }) {
    const date = useDateFormat();
    const [, month = 0, day = 0] = value.split('-').map(Number);

    return (
        <span aria-hidden className="flex min-h-10 min-w-10 shrink-0 flex-col items-center justify-center rounded-field bg-muted tabular-nums">
            <span className="text-base leading-5">{day}</span>
            <span className="text-3xs whitespace-nowrap text-muted-foreground">
                {date.civilMonthShort(month)} {date.weekday(new Date(`${value}T00:00:00Z`).getUTCDay())}
            </span>
        </span>
    );
}

/** The day of a {@link DayTile} for a screen reader, and for everyone where the tile lacks a year that matters; then the time of what starts at one. */
export function DayInWords({ value, time }: { value: string; time?: string | null }) {
    const date = useDateFormat();
    const far = Math.abs(date.civilDaysAgo(value) ?? 0) > FAR;

    return (
        <>
            <time dateTime={value} className={far ? undefined : 'sr-only'}>
                {date.civilDate(value, true)}{' '}
            </time>
            {time && (
                <span>
                    {time}
                    <SiteZone at={`${value}T${time}`} />
                </span>
            )}
        </>
    );
}
