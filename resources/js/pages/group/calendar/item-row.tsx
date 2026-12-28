import { Link } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { Lock, MapPin } from 'lucide-react';
import { DayInWords, DayTile } from '@/components/sections/day-tile';
import { OwnPartMark } from '@/components/own-part-mark';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { daysBetween } from './days';
import type { Item } from './types';
import { useWhen } from './when';

const ROW =
    'flex w-full gap-3 px-4 py-3 text-left transition-colors hover:bg-muted/40 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring sm:px-5';

/** One line of a day. An event opens its page, an entry what the group wrote of it. `dated` leads with the day, for a list that no day stands over, and `isToday` then says so of it. */
export function ItemRow({ item, day, dated = false, isToday = false, groupName, onOpen }: { item: Item; day: string; dated?: boolean; isToday?: boolean; groupName?: string; onOpen: (item: Item) => void }) {
    const t = useT();
    const when = useWhen();
    const EventIcon = CONTENT_KINDS.event.icon;
    const facts = [
        item.end !== item.start && t('Day :n of :count', { n: daysBetween(item.start, day) + 1, count: daysBetween(item.start, item.end) + 1 }),
        (dated || item.endTime !== null) && when.time(item),
        item.entry !== null && item.entry.repeats !== null && when.rhythm(item.entry.repeats, item.entry.start),
        groupName,
    ].filter(Boolean);

    // The time goes with the title's first line, however much stands below it.
    const row = cn(ROW, dated ? 'items-center' : 'items-start');

    const inner = (
        <>
            {dated ? (
                <DayTile value={day} />
            ) : (
                <span className={cn('min-w-14 shrink-0 text-sm leading-6 tabular-nums', item.time === null && 'text-muted-foreground')}>{item.time ?? t('All day')}</span>
            )}
            <span className="min-w-0 flex-1">
                <span className="flex items-start gap-2 leading-6">
                    <span className="mt-1.75 size-2.5 shrink-0 rounded-full bg-(--entry) forced-color-adjust-none" style={{ '--entry': item.color } as CSSProperties} aria-hidden />
                    <span className="min-w-0 wrap-anywhere">{item.title}</span>
                </span>
                <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-muted-foreground empty:hidden">
                    {dated && <DayInWords value={day} />}
                    {isToday && <span className="text-foreground">{t('Today')}</span>}
                    {item.eventId !== null && (
                        <span className="inline-flex items-center gap-1">
                            <EventIcon className="size-3.5" aria-hidden />
                            {t('Event')}
                        </span>
                    )}
                    <OwnPartMark part={item.part} />
                    {item.groupId === null && (
                        <span className="inline-flex items-center gap-1">
                            <Lock className="size-3.5" aria-hidden />
                            {t('Only you')}
                        </span>
                    )}
                    {facts.map((fact) => (
                        <span key={String(fact)} className="wrap-anywhere">
                            {fact}
                        </span>
                    ))}
                    {item.place && (
                        <span className="inline-flex min-w-0 items-center gap-1">
                            <MapPin className="size-3.5 shrink-0" aria-label={t('Place')} role="img" />
                            <span className="line-clamp-2 min-w-0 wrap-anywhere">{item.place}</span>
                        </span>
                    )}
                </span>
            </span>
        </>
    );

    return item.eventId === null ? (
        <button type="button" className={row} onClick={() => onOpen(item)}>
            {inner}
        </button>
    ) : (
        <Link href={`/events/${item.eventId}`} className={row}>
            {inner}
        </Link>
    );
}
