import { usePage } from '@inertiajs/react';
import { EntryRow } from '@/components/entry-row';
import { List, Panel } from '@/components/ui/surface';
import { SiteZone } from '@/components/timestamp';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { useSiteDay } from '@/lib/use-site-day';
import type { PageProps } from '@/types';
import type { UpcomingEvent } from './types';

/** What the reader said yes to. A page left open past midnight drops the events of the day before. */
export function JoinedEventsPanel({ events }: { events: UpcomingEvent[] }) {
    const t = useT();
    const { timezone } = usePage<PageProps>().props;
    const { civilDaysAgo, civilMonthDay } = useDateFormat();
    // Read for the re-render alone: "today" moves at the site's midnight.
    useSiteDay(timezone);

    const ahead = events.filter((event) => (civilDaysAgo(event.openDate) ?? 0) <= 0);
    if (ahead.length === 0) {
        return null;
    }

    const day = (event: UpcomingEvent): string => {
        switch (civilDaysAgo(event.openDate)) {
            case 0:
                return t('Today');
            case -1:
                return t('Tomorrow');
            default:
                return civilMonthDay(event.openDate, true);
        }
    };

    return (
        <Panel flush title={t('Your upcoming events')}>
            <List>
                {ahead.map((event) => (
                    <EntryRow
                        key={event.id}
                        href={`/events/${event.id}`}
                        group={event.group}
                        content={event.name}
                        date={
                            <time dateTime={event.openTime ? `${event.openDate}T${event.openTime}` : event.openDate}>
                                {day(event)}
                                {event.openTime && ` ${event.openTime}`}
                                {event.openTime && <SiteZone at={`${event.openDate}T${event.openTime}`} />}
                            </time>
                        }
                        participantCount={event.participantCount ?? 0}
                    />
                ))}
            </List>
        </Panel>
    );
}
