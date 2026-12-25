import { Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useRef } from 'react';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useConfirm } from '@/components/confirm-dialog';
import { PageTabs, type TabItem } from '@/components/page-tabs';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

/** App\Admin\Content\ContentKind */
type Kind = 'diaries' | 'diary-comments' | 'topics' | 'topic-comments' | 'events' | 'event-comments' | 'participants';

/** App\Admin\Content\ContentList::row() */
interface PostRow {
    id: number;
    text: string;
    /** The name leads to the member's row in the member list. */
    member: { name: string; url: string } | null;
    group: string | null;
    parent: { name: string; url: string } | null;
    visibility: string | null;
    openDate: string | null;
    comments: Hanging | null;
    participants: Hanging | null;
    createdAt: string | null;
}

interface Hanging {
    count: number;
    url: string;
}

/** App\Admin\Content\ContentList::columns() */
type ColumnKey = 'id' | 'text' | 'parent' | 'group' | 'member' | 'visibility' | 'open_date' | 'participants' | 'comments' | 'created_at';

/** App\Admin\Content\ContentScreen::toProps() */
interface Props extends ScreenProps {
    kind: Kind;
    tabs: (TabItem & { label: string })[];
    columns: ColumnKey[];
    sortable: string[];
    list: ListProps<PostRow>;
}

export default function PostsPage({ title, note, links, url, kind, tabs, columns, sortable, list }: Props) {
    const t = useT();
    const all: Record<ColumnKey, Omit<Column<PostRow>, 'key'>> = {
        id: { label: 'ID', cell: (row) => row.id },
        text: { label: kind.endsWith('comments') ? t('Body') : t('Title'), phone: 'title', cell: (row) => <Clamped>{row.text}</Clamped> },
        parent: {
            label: kind === 'diary-comments' ? t('%Diary%') : kind === 'topic-comments' ? t('%Topic%') : t('Event'),
            cell: (row) => row.parent && <Inner url={row.parent.url}>{row.parent.name}</Inner>,
        },
        group: { label: t('%Community%'), cell: (row) => row.group && <Clamped>{row.group}</Clamped> },
        member: {
            label: t('Member'),
            phone: kind === 'participants' ? 'title' : undefined,
            cell: (row) => row.member && <Inner url={row.member.url}>{row.member.name}</Inner>,
        },
        visibility: { label: t('Visibility'), nowrap: true, cell: (row) => row.visibility },
        open_date: { label: t('Event Date'), nowrap: true, cell: (row) => row.openDate },
        participants: { label: t('Participants'), cell: (row) => <Count {...row.participants} /> },
        comments: { label: t('Comments'), cell: (row) => <Count {...row.comments} /> },
        created_at: { label: t('Created At'), nowrap: true, cell: (row) => row.createdAt },
    };

    return (
        <>
            <ScreenHead title={title} note={note} links={links} />
            <PageTabs ariaLabel={title} items={tabs} />
            <DataList
                key={kind}
                name={`posts-${kind}`}
                title={title}
                list={list}
                columns={columns.map((key) => ({ key, sortable: sortable.includes(key), ...all[key] }))}
                searchLabel={t('Words, ID or name')}
                rowLabel={nameOf}
                rowActions={(row) => <DeleteButton row={row} kind={kind} url={url} />}
            />
        </>
    );
}

const nameOf = (row: PostRow) => row.text || `ID: ${row.id}`;

const Clamped = ({ children }: { children: string }) => <span className="min-w-24 md:line-clamp-2 [overflow-wrap:anywhere]">{children}</span>;

const Inner = ({ url, children }: { url: string; children: string }) => (
    <Link href={url} className="min-w-24 md:line-clamp-2 underline underline-offset-4 [overflow-wrap:anywhere]">
        {children}
    </Link>
);

function Count({ count = 0, url }: Partial<Hanging>) {
    return count === 0 || url === undefined ? (
        <>0</>
    ) : (
        <Link href={url} className="inline-flex min-h-6 min-w-6 items-center underline underline-offset-4">
            {count}
        </Link>
    );
}

function DeleteButton({ row, kind, url }: { row: PostRow; kind: Kind; url: string }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);
    const name = nameOf(row);

    const participant = kind === 'participants';
    const label = participant ? t('Remove :name', { name }) : t('Delete :name', { name });

    const press = async () => {
        const description = participant
            ? t('The member is taken out of the event and is not told.')
            : kind.endsWith('comments')
              ? t('The pictures in it are deleted with it. This cannot be undone.')
              : t('The comments and pictures on it are deleted with it. This cannot be undone.');
        const question = participant
            ? { title: label, description, confirmLabel: t('Remove from the participants') }
            : { title: t('Delete :name?', { name }), description, confirmLabel: t('Delete') };
        if (await confirm({ ...question, danger: true, opener: trigger.current })) {
            router.delete(`${url}/${kind}/${row.id}`, { preserveScroll: true });
        }
    };

    return (
        <Button ref={trigger} variant="ghost" size="icon" aria-label={label} onClick={() => void press()}>
            <Trash2 className="size-5" aria-hidden />
        </Button>
    );
}
