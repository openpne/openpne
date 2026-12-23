import { Link, usePage } from '@inertiajs/react';
import { Avatar } from '@/components/avatar';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useDateFormat } from '@/lib/use-date-format';
import { useSiteDay } from '@/lib/use-site-day';
import type { PageProps, PersonTile } from '@/types';

export interface TodaysBirthdays {
    /** The site's calendar day they fall on, `Y-m-d`. */
    date: string;
    people: PersonTile[];
    /** How many there are beyond `people`. */
    more: number;
}

/** Named, unlike the faces grids: whose birthday it is is the news. */
export function BirthdaysPanel({ birthdays }: { birthdays: TodaysBirthdays | null }) {
    const t = useT();
    const { timezone } = usePage<PageProps>().props;
    const { civilDaysAgo } = useDateFormat();
    // Read for the re-render alone: a page left open past midnight stops calling them today's.
    useSiteDay(timezone);

    if (birthdays === null || civilDaysAgo(birthdays.date) !== 0) {
        return null;
    }

    return (
        <Panel title={t("Today's birthdays")}>
            <ul className="flex flex-wrap items-center gap-x-4 gap-y-1">
                {birthdays.people.map((person) => (
                    <li key={person.id} className="min-w-0 max-w-full">
                        <Link href={person.href} className="flex min-h-11 items-center gap-2 text-sm text-foreground hover:underline">
                            <Avatar id={person.id} name={person.name} src={person.imageUrl} color={person.avatarColor} isAi={person.isAi} size="sm" decorative />
                            <span className="min-w-0 truncate">{markedName(person.name, person.isAi, t)}</span>
                        </Link>
                    </li>
                ))}
                {birthdays.more > 0 && <li className="text-sm text-muted-foreground">{t('and :count more', { count: birthdays.more })}</li>}
            </ul>
        </Panel>
    );
}
