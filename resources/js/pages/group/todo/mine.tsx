import { Head } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import { Heading } from '@/components/ui/heading';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { ListCard } from './list-card';
import { TodoDialog } from './todo-dialog';
import { TodoRow } from './todo-row';
import type { Todo } from './types';
import { byDue, useStanding } from './use-todo';

interface Props {
    /** With what was done a moment ago, as in `free`. */
    assigned: Todo[];
    free: Todo[];
    own: Todo[];
    ownDoneCount: number;
}

/** What the member has to do, over all their groups. */
export default function MyTodo({ assigned, free, own, ownDoneCount }: Props) {
    const t = useT();
    const [open, setOpen] = useState<Todo | null>(null);
    const standing = useStanding([...assigned, ...free]);
    const rows = (todos: Todo[], personSaid = false) =>
        todos
            .filter(standing)
            .sort(byDue)
            .map((one) => <TodoRow key={one.id} todo={one} personSaid={personSaid} onOpen={() => setOpen(one)} />);
    const [mine, untaken] = [rows(assigned, true), rows(free)];

    return (
        <>
            <Head title={t('To-dos')} />
            <Section title={t('Assigned to you')}>{mine.length === 0 ? <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('Nothing is assigned to you.')}</p> : <List>{mine}</List>}</Section>
            {untaken.length > 0 && (
                <Section title={t('Nobody does these yet')}>
                    <List>{untaken}</List>
                </Section>
            )}
            <ListCard list={{ id: null, name: t('Your own'), plain: false, doneCount: ownDoneCount, todos: own }} groupId={null} onOpen={setOpen} />
            <TodoDialog todo={open} groupId={open?.group?.id ?? null} onClose={() => setOpen(null)} />
        </>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="pt-2">
            <Heading as="h2" variant="section" className="mx-1 mb-2">
                {title}
            </Heading>
            <Panel flush>{children}</Panel>
        </section>
    );
}
