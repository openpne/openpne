import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { HomeSection } from '@/components/sections/home-section';
import { List, ListRow, stretchedLink } from '@/components/ui/surface';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { useDoneBefore } from './list-card';
import { TodoDialog } from './todo-dialog';
import { TodoRow } from './todo-row';
import type { Todo } from './types';
import { byDue } from './use-todo';

const ROWS = 3;

export interface TodosAhead {
    /** The most urgent, with what was done a moment ago. */
    todos: Todo[];
    /** The lists to tick alone that have something left. */
    plain: { id: number; name: string; left: number }[];
}

/** On the group's page: what waits, the late and the near first. With nothing to do it is not drawn. */
export function TodoSection({ groupId, todos, plain }: TodosAhead & { groupId: number }) {
    const t = useT();
    const [open, setOpen] = useState<number | null>(null);
    const doneBefore = useDoneBefore(todos);
    const rows = todos.filter(({ id, done }) => !done || !doneBefore.has(id)).sort(byDue).slice(0, ROWS);
    if (rows.length === 0 && plain.length === 0) {
        return null;
    }
    const href = `/groups/${groupId}/todo`;

    return (
        <HomeSection title={t('To-dos')} icon={CONTENT_KINDS.todo.icon} viewAll={{ label: t('View all'), href }} flush>
            <List>
                {rows.map((one) => (
                    <TodoRow key={one.id} todo={one} onOpen={() => setOpen(one.id)} />
                ))}
                {plain.map((one) => (
                    <ListRow key={one.id} rowLink>
                        <Link href={href} className={`${stretchedLink} min-w-0 flex-1 wrap-anywhere`}>
                            {one.name}
                        </Link>
                        <span className="shrink-0 text-sm text-muted-foreground">{t(':count left', { count: one.left })}</span>
                    </ListRow>
                ))}
            </List>
            <TodoDialog todo={todos.find(({ id }) => id === open) ?? null} groupId={groupId} onClose={() => setOpen(null)} />
        </HomeSection>
    );
}
