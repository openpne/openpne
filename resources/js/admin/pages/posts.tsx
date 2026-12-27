import { Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useConfirm } from '@/components/confirm-dialog';
import { PageTabs, type TabItem } from '@/components/page-tabs';
import { Spinner } from '@/components/spinner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import { focused } from '@/lib/return-focus';

/** App\Admin\Content\ContentKind */
type Kind = 'diaries' | 'diary-comments' | 'timeline' | 'timeline-replies' | 'topics' | 'topic-comments' | 'events' | 'event-comments' | 'participants';

/** The kinds that hang on a post; the others but one have what hangs on them. */
const hangs = (kind: Kind) => kind.endsWith('comments') || kind === 'timeline-replies';

/** App\Admin\Content\ContentList::row() */
interface PostRow {
    id: number;
    text: string;
    /** Null for what an administrator cannot read: a diary or a timeline post for its author only, what hangs on it, and a participant. */
    readUrl: string | null;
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

/** App\Admin\Content\PostReading::of() */
interface Reading {
    title: string | null;
    body: string;
    details: { label: string; text: string }[];
    pictures: string[];
    files: { name: string; url: string }[];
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
    kindLabel: string;
    tabs: (TabItem & { label: string })[];
    columns: ColumnKey[];
    sortable: string[];
    list: ListProps<PostRow>;
}

export default function PostsPage({ title, note, links, url, kind, kindLabel, tabs, columns, sortable, list }: Props) {
    const t = useT();
    const askToDelete = useDelete(kind, url);
    const [reading, setReading] = useState<PostRow | null>(null);
    const all: Record<ColumnKey, Omit<Column<PostRow>, 'key'>> = {
        id: { label: 'ID', cell: (row) => row.id },
        text: {
            label: hangs(kind) || kind === 'timeline' ? t('Body') : t('Title'),
            phone: 'title',
            cell: (row) =>
                row.readUrl === null ? (
                    <Clamped>{row.text}</Clamped>
                ) : (
                    <button
                        type="button"
                        aria-haspopup="dialog"
                        className="min-h-6 min-w-24 text-left underline underline-offset-4 md:line-clamp-2 [overflow-wrap:anywhere]"
                        onClick={() => setReading(row)}
                    >
                        {row.text}
                    </button>
                ),
        },
        parent: {
            label:
                kind === 'timeline-replies' ? t('%Activity% post') : kind === 'diary-comments' ? t('%Diary%') : kind === 'topic-comments' ? t('%Topic%') : t('Event'),
            cell: (row) => row.parent && <Inner url={row.parent.url}>{row.parent.name}</Inner>,
        },
        group: { label: t('%Community%'), cell: (row) => row.group && <Clamped>{row.group}</Clamped> },
        member: {
            label: t('Member'),
            isName: true,
            phone: kind === 'participants' ? 'title' : undefined,
            cell: (row) => row.member && <Inner url={row.member.url}>{row.member.name}</Inner>,
        },
        visibility: { label: t('Visibility'), nowrap: true, cell: (row) => row.visibility },
        open_date: { label: t('Event Date'), nowrap: true, cell: (row) => row.openDate },
        participants: { label: t('Participants'), cell: (row) => <Count {...row.participants} /> },
        comments: { label: kind === 'timeline' ? t('Replies') : t('Comments'), cell: (row) => <Count {...row.comments} /> },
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
                rowActions={(row) => <DeleteButton row={row} kind={kind} onPress={askToDelete} />}
            />
            {reading?.readUrl && (
                <ReadDialog
                    key={reading.id}
                    row={reading}
                    url={reading.readUrl}
                    name={kindLabel}
                    onClose={() => setReading(null)}
                    onDelete={(opener) => void askToDelete(reading, opener)}
                />
            )}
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

/** Asks, then deletes: from the list, or from the post being read. */
function useDelete(kind: Kind, url: string) {
    const t = useT();
    const confirm = useConfirm();

    return async (row: PostRow, opener: HTMLElement | null) => {
        const name = nameOf(row);
        const question =
            kind === 'participants'
                ? {
                      title: t('Remove :name', { name }),
                      description: t('The member is taken out of the event and is not told.'),
                      confirmLabel: t('Remove from the participants'),
                  }
                : {
                      title: t('Delete :name?', { name }),
                      description: hangs(kind)
                          ? t('The pictures in it are deleted with it. This cannot be undone.')
                          : kind === 'timeline'
                            ? t('The replies and pictures on it are deleted with it. This cannot be undone.')
                            : t('The comments and pictures on it are deleted with it. This cannot be undone.'),
                      confirmLabel: t('Delete'),
                  };
        if (await confirm({ ...question, danger: true, opener })) {
            router.delete(`${url}/${kind}/${row.id}`, { preserveScroll: true });
        }
    };
}

function DeleteButton({ row, kind, onPress }: { row: PostRow; kind: Kind; onPress: (row: PostRow, opener: HTMLElement | null) => Promise<void> }) {
    const t = useT();
    const trigger = useRef<HTMLButtonElement>(null);
    const name = nameOf(row);

    return (
        <Button
            ref={trigger}
            variant="ghost"
            size="icon"
            aria-label={kind === 'participants' ? t('Remove :name', { name }) : t('Delete :name', { name })}
            onClick={() => void onPress(row, trigger.current)}
        >
            <Trash2 className="size-5" aria-hidden />
        </Button>
    );
}

function ReadDialog({
    row,
    url,
    name,
    onClose,
    onDelete,
}: {
    row: PostRow;
    url: string;
    /** What heads a post that has no title. */
    name: string;
    onClose: () => void;
    onDelete: (opener: HTMLElement | null) => void;
}) {
    const t = useT();
    const [post, setPost] = useState<Reading | 'gone' | 'failed' | null>(null);
    const [opener] = useState(focused);
    const deleting = useRef(false);

    useEffect(() => {
        const controller = new AbortController();
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then(async (response) => {
                if (response.status === 401 || response.status === 403) {
                    // The sign-in or the panel's entry has expired: the page itself leads to the password, as any press in the panel does.
                    window.location.reload();
                } else if (response.status === 404) {
                    setPost('gone');
                } else {
                    setPost(response.ok ? ((await response.json()) as Reading) : 'failed');
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setPost('failed');
                }
            });

        return () => controller.abort();
    }, [url]);

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                className="max-w-xl"
                onOpenAutoFocus={(event) => {
                    // The one button in it is Delete; the post is what to start from, and the arrows then scroll it.
                    event.preventDefault();
                    (event.currentTarget as HTMLElement).focus({ preventScroll: true });
                }}
                onCloseAutoFocus={(event) => {
                    // The question that follows has the focus by now.
                    if (deleting.current) {
                        event.preventDefault();
                    }
                }}
            >
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8 [overflow-wrap:anywhere]">
                        {(typeof post === 'object' && post?.title) || name}
                    </Heading>
                </DialogTitle>
                <p className="mt-1 text-sm text-muted-foreground [overflow-wrap:anywhere]">
                    {row.member && (
                        <>
                            <Link href={row.member.url} className="underline underline-offset-4">
                                {row.member.name}
                            </Link>
                            {' / '}
                        </>
                    )}
                    {[row.createdAt, row.visibility].filter(Boolean).join(' / ')}
                </p>
                <div aria-live="polite" aria-busy={post === null} className="my-4 space-y-4 text-sm leading-relaxed">
                    {post === null ? (
                        <p className="flex justify-center py-6 text-muted-foreground">
                            <Spinner size={6} />
                        </p>
                    ) : post === 'gone' ? (
                        <p>{t('This post can no longer be read here.')}</p>
                    ) : post === 'failed' ? (
                        <p>{t('Could not load. Try again.')}</p>
                    ) : (
                        <>
                            {post.body !== '' && <p className="whitespace-pre-wrap [overflow-wrap:anywhere]">{post.body}</p>}
                            {post.details.length > 0 && (
                                <dl className="space-y-2">
                                    {post.details.map(({ label, text }) => (
                                        <div key={label}>
                                            <dt className="text-muted-foreground">{label}</dt>
                                            <dd className="whitespace-pre-wrap [overflow-wrap:anywhere]">{text}</dd>
                                        </div>
                                    ))}
                                </dl>
                            )}
                            {post.pictures.map((picture, index) => (
                                <img
                                    key={picture}
                                    src={picture}
                                    alt={t('Photo :n', { n: index + 1 })}
                                    className="max-h-80 max-w-full rounded-md object-contain"
                                />
                            ))}
                            {post.files.length > 0 && (
                                <ul className="space-y-1">
                                    {post.files.map((file) => (
                                        <li key={file.url}>
                                            <a href={file.url} className="inline-flex min-h-6 items-center underline underline-offset-4 [overflow-wrap:anywhere]">
                                                {file.name}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </>
                    )}
                </div>
                <Button
                    variant="destructive"
                    onClick={() => {
                        deleting.current = true;
                        onClose();
                        onDelete(opener);
                    }}
                >
                    {t('Delete')}
                </Button>
            </DialogContent>
        </Dialog>
    );
}
