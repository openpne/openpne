import { Plus } from 'lucide-react';
import { useState } from 'react';
import { HomeSection } from '@/components/sections/home-section';
import { ActionLink } from '@/components/ui/action-link';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { itemsOf } from './days';
import { EntryDialog, type Shown } from './entry-dialog';
import { ItemRow } from './item-row';
import type { CalendarEvent, Entry } from './types';
import { useWhen } from './when';

const MOST = 3;

/** On the group's page: what comes next, by its day. With nothing planned it is drawn for who can plan something, as the sections beside it are. */
export function Upcoming({ group, today, canWrite, entries, events }: { group: { id: number; name: string }; today: string; canWrite: boolean; entries: Entry[]; events: CalendarEvent[] }) {
    const t = useT();
    const when = useWhen();
    const [shown, setShown] = useState<Shown | null>(null);
    const items = itemsOf(entries, events).slice(0, MOST);
    if (items.length === 0 && !canWrite) {
        return null;
    }
    const dayOf = (at: number) => (items[at]!.start < today ? today : items[at]!.start);

    return (
        <HomeSection title={t('Coming up')} icon={CONTENT_KINDS.calendar.icon} viewAll={{ label: t('Calendar'), href: `/groups/${group.id}/calendar` }}>
            {items.length === 0 && <p className="text-sm text-muted-foreground">{t('Nothing planned')}</p>}
            <ul className="-mx-2 empty:hidden">
                {items.map((item, at) => (
                    <li key={item.key}>
                        {(at === 0 || dayOf(at) !== dayOf(at - 1)) && (
                            <p className="px-2 pt-1 text-xs text-muted-foreground">{[when.day(dayOf(at)), dayOf(at) === today && t('Today')].filter(Boolean).join(' ')}</p>
                        )}
                        <ItemRow item={item} day={dayOf(at)} onOpen={() => item.entry !== null && setShown({ kind: 'entry', entry: item.entry, day: item.start })} />
                    </li>
                ))}
            </ul>
            {canWrite && (
                <div className="mt-3">
                    <ActionLink href={`/groups/${group.id}/calendar`} variant="outline" size="sm">
                        <Plus className="size-4" strokeWidth={2.25} aria-hidden />
                        {t('Add an entry')}
                    </ActionLink>
                </div>
            )}
            <EntryDialog shown={shown} groupName={() => group.name} canWrite={() => canWrite} onClose={() => setShown(null)} />
        </HomeSection>
    );
}
