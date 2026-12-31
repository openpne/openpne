import { Head } from '@inertiajs/react';
import { useT } from '@/lib/i18n';
import { Board, type BoardProps } from './board';
import type { GroupRef, OpenList } from './types';

/** The to-dos of a group. */
export default function GroupTodo({ group, list, ...board }: BoardProps & { group: GroupRef; list: OpenList | null }) {
    const t = useT();

    return (
        <>
            <Head title={`${t('To-dos')} - ${group.name}`} />
            <Board {...board} group={group} groups={[group]} list={list} mineLeft={null} />
        </>
    );
}
