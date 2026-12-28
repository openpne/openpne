import { Head } from '@inertiajs/react';
import { ListPlus } from 'lucide-react';
import { useState } from 'react';
import { PageTabs } from '@/components/page-tabs';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { ListCard } from './list-card';
import { ListDialog } from './list-dialog';
import { TodoDialog } from './todo-dialog';
import type { TodoList } from './types';

/** The to-dos of a group, list by list. */
export default function GroupTodo({ group, lists }: { group: { id: number; name: string }; lists: TodoList[] }) {
    const t = useT();
    const [open, setOpen] = useState<number | null>(null);
    const [editing, setEditing] = useState<TodoList | 'new' | null>(null);
    const add = (
        <Button variant={lists.length === 0 ? 'default' : 'outline'} className={lists.length === 0 ? 'mt-4' : 'mt-2'} onClick={() => setEditing('new')}>
            <ListPlus className="size-4" aria-hidden />
            {t('Add a list')}
        </Button>
    );

    return (
        <>
            <Head title={`${t('To-dos')} - ${group.name}`} />
            <PageTabs
                ariaLabel={t('To-dos')}
                items={[
                    { href: `/groups/${group.id}/todo`, label: t('This %community%'), active: true },
                    { href: '/todo', label: t('Your to-dos'), active: false },
                ]}
            />
            {lists.length === 0 ? (
                <Panel>
                    <p>{t('Lists of what is to be done, for everyone in this %community%.')}</p>
                    <p className="mt-1 text-sm text-muted-foreground">{t('Any member can add to them and tick what is done.')}</p>
                    {add}
                </Panel>
            ) : (
                <>
                    {lists.map((list) => (
                        <ListCard key={list.id} list={list} groupId={group.id} onOpen={(todo) => setOpen(todo.id)} onEdit={() => setEditing(list)} />
                    ))}
                    {add}
                </>
            )}
            <TodoDialog todo={lists.flatMap(({ todos }) => todos).find(({ id }) => id === open) ?? null} groupId={group.id} lists={lists} onClose={() => setOpen(null)} />
            <ListDialog shown={editing} groupId={group.id} onClose={() => setEditing(null)} />
        </>
    );
}
