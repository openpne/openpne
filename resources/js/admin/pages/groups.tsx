import { Link, router } from '@inertiajs/react';
import { Ellipsis } from 'lucide-react';
import { useRef } from 'react';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useT } from '@/lib/i18n';

/** App\Admin\Groups\GroupList::row() */
interface GroupRow {
    id: number;
    name: string;
    category: string | null;
    admin: string | null;
    subAdmins: string[];
    members: number;
    policy: string;
    isDefault: boolean;
    createdAt: string | null;
}

/** App\Admin\Groups\GroupListScreen::toProps() */
interface Props extends ScreenProps {
    list: ListProps<GroupRow>;
    deleteNote: string;
}

/** With the search, order and page of the list, which the form goes back to. */
const editUrl = (url: string, id: number) => `${url}/${id}/edit${window.location.search}`;

export default function GroupsPage({ title, note, links, url, list, deleteNote }: Props) {
    const t = useT();
    const columns: Column<GroupRow>[] = [
        { key: 'id', label: 'ID', sortable: true, cell: (row) => row.id },
        {
            key: 'name',
            label: t('Name'),
            sortable: true,
            phone: 'title',
            cell: (row) => (
                <Link href={editUrl(url, row.id)} className="underline underline-offset-4 wrap-break-word md:block md:max-w-28 md:break-keep 2xl:max-w-48">
                    {row.name}
                </Link>
            ),
        },
        { key: 'category', label: t('Category'), cell: (row) => row.category },
        { key: 'admin', label: t('Admin'), isName: true, cell: (row) => row.admin },
        { key: 'sub_admins', label: t('Sub-admin'), optional: true, cell: (row) => row.subAdmins.join(t(', ')) || null },
        { key: 'members', label: t('Member count'), sortable: true, cell: (row) => row.members },
        { key: 'policy', label: t('Join policy'), nowrap: true, cell: (row) => row.policy },
        { key: 'default', label: t('Joined automatically on registration'), cell: (row) => (row.isDefault ? t('Yes') : null) },
        { key: 'created_at', label: t('Created At'), sortable: true, nowrap: true, cell: (row) => row.createdAt },
    ];

    return (
        <>
            <ScreenHead title={title} note={note} links={links} />
            <DataList
                name="groups"
                title={title}
                list={list}
                columns={columns}
                searchLabel={t('Name or ID')}
                rowLabel={(row) => row.name}
                rowActions={(row) => <RowMenu row={row} editUrl={editUrl(url, row.id)} url={`${url}/${row.id}`} deleteNote={deleteNote} />}
            />
        </>
    );
}

function RowMenu({ row, url, editUrl, deleteNote }: { row: GroupRow; url: string; editUrl: string; deleteNote: string }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);
    const { name, isDefault } = row;

    const ask = async (label: string, description: string, run: () => void) => {
        if (await confirm({ title: `${label}: ${name}`, description, confirmLabel: label, whole: true, opener: trigger.current })) {
            run();
        }
    };
    const toggleDefault = () =>
        ask(
            isDefault ? t('Stop joining automatically on registration') : t('Join automatically on registration'),
            isDefault
                ? t('Members who register from now on no longer start out in this %community%. Current members stay.')
                : t(
                      'Members who register from now on start out in this %community%. Members already registered are not added; use Add all members for them.',
                  ),
            () => router.post(`${url}/default`, { default: !isDefault }, { preserveScroll: true }),
        );
    const addAll = () =>
        ask(t('Add all members'), t('Add every member who is not already in this %community%. This may take a while on large sites.'), () =>
            router.post(`${url}/members`, {}, { preserveScroll: true }),
        );
    const remove = async () => {
        const question = { title: t('Delete :name?', { name }), description: deleteNote, confirmLabel: t('Delete') };
        if (await confirm({ ...question, danger: true, whole: true, opener: trigger.current })) {
            router.delete(url, { preserveScroll: true });
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button ref={trigger} variant="ghost" size="icon" aria-label={t('Operations on :name', { name })}>
                    <Ellipsis className="size-5" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem asChild>
                    <Link href={editUrl}>{t('Edit')}</Link>
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => void toggleDefault()}>
                    {isDefault ? t('Stop joining automatically on registration') : t('Join automatically on registration')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => void addAll()}>{t('Add all members')}</DropdownMenuItem>
                <DropdownMenuItem variant="destructive" onSelect={() => void remove()}>
                    {t('Delete')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
