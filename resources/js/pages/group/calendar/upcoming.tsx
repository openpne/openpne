import { useState } from 'react';
import { HomeSection } from '@/components/sections/home-section';
import { groupColor, groupColorName, type IdentityColor } from '@/components/sections/identity-visual';
import { AddRow } from '@/components/sections/section-row';
import { List } from '@/components/ui/surface';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { comingUp, itemsOf } from './days';
import { EntryDialog, type Shown } from './entry-dialog';
import { ItemRow } from './item-row';
import type { CalendarEvent, Entry } from './types';

/** On the group's page: what comes next, by its day. With nothing soon it is drawn for who can add something, as a way to the calendar. */
export function Upcoming({ group, today, canWrite, entries, events }: { group: { id: number; name: string; color: IdentityColor | null }; today: string; canWrite: boolean; entries: Entry[]; events: CalendarEvent[] }) {
    const t = useT();
    const [shown, setShown] = useState<Shown | null>(null);
    const items = comingUp(itemsOf(entries, events, () => groupColor(group)), today);
    if (items.length === 0 && !canWrite) {
        return null;
    }
    const dayOf = (at: number) => (items[at]!.start < today ? today : items[at]!.start);

    return (
        <HomeSection title={t('Coming up')} icon={CONTENT_KINDS.calendar.icon} viewAll={{ label: t('Calendar'), href: `/groups/${group.id}/calendar` }} flush>
            <List>
                {items.map((item, at) => (
                    <li key={item.key}>
                        <ItemRow dated isToday={dayOf(at) === today} item={item} day={dayOf(at)} onOpen={() => item.entry !== null && setShown({ kind: 'entry', entry: item.entry, day: item.start })} />
                    </li>
                ))}
                {canWrite && <AddRow href={`/groups/${group.id}/calendar`}>{t('Add an entry')}</AddRow>}
            </List>
            <EntryDialog shown={shown} groupName={() => group.name} groupColor={() => groupColorName(group)} canWrite={() => canWrite} onClose={() => setShown(null)} />
        </HomeSection>
    );
}
