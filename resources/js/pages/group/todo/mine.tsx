import { Head } from '@inertiajs/react';
import { useT } from '@/lib/i18n';
import { Board, type BoardProps } from './board';
import type { GroupRef, OpenList } from './types';

interface Props extends BoardProps {
    /** null where what the member has to do is open. */
    list: OpenList | null;
    mine: Pick<OpenList, 'todos' | 'doneCount'> | null;
    mineLeft: number;
    groups: GroupRef[];
}

/** What the member has to do, and the lists of all their groups. */
export default function MyTodo({ list, mine, ...board }: Props) {
    const t = useT();

    return (
        <>
            <Head title={t('To-dos')} />
            <Board {...board} group={null} list={list ?? { id: null, name: t('Your to-dos'), plain: false, group: null, doneCount: mine?.doneCount ?? 0, todos: mine?.todos ?? [] }} />
        </>
    );
}
