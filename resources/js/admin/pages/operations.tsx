import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useT } from '@/lib/i18n';

/** App\Admin\Operations\OperationList::row() */
interface OperationRow {
    id: number;
    createdAt: string;
    actor: string;
    actorId: number | null;
    operation: string;
    note: string | null;
}

/** App\Admin\Operations\OperationHistoryScreen::toProps() */
interface Props extends ScreenProps {
    list: ListProps<OperationRow>;
}

export default function OperationsPage({ title, note, links, list }: Props) {
    const t = useT();
    const columns: Column<OperationRow>[] = [
        { key: 'created_at', label: t('Date and time'), nowrap: true, phone: 'plain', cell: (row) => row.createdAt },
        {
            key: 'actor',
            label: t('Administrator'),
            phone: 'plain',
            cell: (row) => <WithNote note={row.actorId === null ? null : `ID: ${row.actorId}`}>{row.actor}</WithNote>,
        },
        { key: 'operation', label: t('Operation'), phone: 'title', cell: (row) => <WithNote note={row.note}>{row.operation}</WithNote> },
    ];

    return (
        <>
            <ScreenHead title={title} note={note} links={links} />
            <DataList name="operations" title={title} list={list} columns={columns} rowLabel={(row) => row.operation} />
        </>
    );
}

const WithNote = ({ note, children }: { note: string | null; children: string }) => (
    <div className="min-w-32 [overflow-wrap:anywhere]">
        {children}
        {note && <div className="text-xs text-muted-foreground">{note}</div>}
    </div>
);
