import { Link } from '@inertiajs/react';
import { ArrowUpDown, Import, ListPlus, Menu } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { SortableList } from '@/components/sortable-list';
import { Button, buttonVariants } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { ImportDialog } from './import-dialog';
import { ListCard } from './list-card';
import { ListDialog } from './list-dialog';
import { TodoDialog } from './todo-dialog';
import type { GroupRef, ListChoice, OpenList, Todo } from './types';
import { focused, useOrder, useOthersChanges } from './use-todo';

/** What the page of a group and that of a member are both sent. */
export interface BoardProps {
    /** To choose from, group by group. */
    lists: ListChoice[];
    mark: string;
}

interface Props extends BoardProps {
    /** Of whose lists it is, or null for those of every group and what the member has to do. */
    group: GroupRef | null;
    /** null only in a group that has none. */
    list: OpenList | null;
    /** Where a new list can be made. */
    groups: GroupRef[];
    mineLeft: number | null;
}

/** One list at a time, and the others a press away: a list that is used every day must not stand below the rest. */
export function Board({ group, list, lists, groups, mineLeft, mark }: Props) {
    const t = useT();
    // Each form is of what it was opened for: another list may come to stand behind it once somebody deletes this one.
    const [open, setOpen] = useState<{ todo: Todo; groupId: number | null } | null>(null);
    const [editing, setEditing] = useState<OpenList | 'new' | null>(null);
    const [choosing, setChoosing] = useState(false);
    const [importing, setImporting] = useState<{ groupId: number | null; lists: ListChoice[] } | null>(null);
    // Another list may have been opened meanwhile.
    const [sorted, setSorted] = useState<number | null | undefined>(undefined);
    const sorting = list !== null && sorted === list.id;
    const addressOf = (id: number | null) => (id === null ? '/todo/own' : `${group === null ? '' : `/groups/${group.id}`}/todo/lists/${id}`);
    useOthersChanges(mark, { ...(group === null ? {} : { group: group.id }), ...(list?.id == null ? {} : { list: list.id }) }, sorting);

    const strip = useRef<HTMLElement>(null);
    // Opened from elsewhere, its button may be beyond the edge.
    useEffect(() => {
        const row = strip.current;
        const current = row?.querySelector<HTMLElement>('[aria-current]');
        if (row && current) {
            const [outer, inner] = [row.getBoundingClientRect(), current.getBoundingClientRect()];
            if (inner.left < outer.left || inner.right > outer.right) {
                row.scrollLeft += inner.left - outer.left - (outer.width - inner.width) / 2;
            }
        }
    }, [list?.id]);

    const chip = (id: number | null, name: string, left: number, of: string | null) => {
        const on = list?.id === id;

        return (
            <Link
                key={id ?? 'mine'}
                href={addressOf(id)}
                replace
                preserveScroll
                aria-current={on ? 'page' : undefined}
                className={cn(
                    'flex min-h-11 max-w-full shrink-0 flex-col justify-center rounded-xl border px-3 py-1 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                    on ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card hover:bg-accent',
                )}
            >
                <span className="flex items-baseline gap-1.5 text-sm">
                    <span className="max-w-52 min-w-0 truncate">{name}</span>
                    <span className={cn('text-xs', !on && 'text-muted-foreground')}>
                        <span aria-hidden>{left}</span>
                        <span className="sr-only">{t(':count left', { count: left })}</span>
                    </span>
                </span>
                {of !== null && <span className={cn('max-w-52 truncate text-2xs leading-tight', !on && 'text-muted-foreground')}>{of}</span>}
            </Link>
        );
    };
    const importFrom = (
        <Button
            variant="outline"
            onClick={() => {
                const groupId = group?.id ?? list?.group?.id ?? null;
                setImporting({ groupId, lists: lists.filter((one) => one.group.id === groupId) });
            }}
        >
            <Import className="size-4" aria-hidden />
            {t('Bring from another app')}
        </Button>
    );

    return (
        <>
            {list === null ? (
                <Panel>
                    <p>{t('Lists of what is to be done, for everyone in this %community%.')}</p>
                    <p className="mt-1 text-sm text-muted-foreground">{t('Any member can add to them and tick what is done.')}</p>
                    <div className="mt-4 flex flex-wrap gap-2">
                        <Button onClick={() => setEditing('new')}>
                            <ListPlus className="size-4" aria-hidden />
                            {t('Add a list')}
                        </Button>
                        {importFrom}
                    </div>
                </Panel>
            ) : (
                <>
                    <div className="flex items-stretch gap-2">
                        <Button variant="outline" className="h-auto min-h-11 shrink-0" aria-haspopup="dialog" onClick={() => setChoosing(true)}>
                            <Menu className="size-4" aria-hidden />
                            {t('Lists')}
                        </Button>
                        {/* `relative`, or the words in it that only a screen reader reads would widen the page. */}
                        <nav ref={strip} aria-label={t('Lists')} className="relative -my-1 flex min-w-0 flex-1 gap-2 overflow-x-auto py-1 [scrollbar-width:none]">
                            {group === null && chip(null, t('Your to-dos'), mineLeft ?? 0, null)}
                            {lists.map((one) => chip(one.id, one.name, one.left, group === null ? one.group.name : null))}
                        </nav>
                    </div>
                    <ListCard
                        key={list.id ?? 'mine'}
                        list={list}
                        groupSaid={group === null}
                        sorting={sorting}
                        onSort={(on) => setSorted(on ? list.id : undefined)}
                        onOpen={(todo) => setOpen({ todo, groupId: todo.group?.id ?? (todo.listId === null ? null : (list.group?.id ?? null)) })}
                        onEdit={list.id === null ? undefined : () => setEditing(list)}
                    />
                    <div className="mt-2">{importFrom}</div>
                </>
            )}
            <Dialog open={choosing} onOpenChange={setChoosing}>
                <DialogContent closeLabel={t('Close')} aria-describedby={undefined} onOpenAutoFocus={focusDialogOnTouch}>
                    <Choose
                        {...{ group, lists, mineLeft, addressOf }}
                        current={list?.id ?? null}
                        onAdd={
                            groups.length === 0
                                ? undefined
                                : () => {
                                      setChoosing(false);
                                      setEditing('new');
                                  }
                        }
                        onChosen={() => setChoosing(false)}
                    />
                </DialogContent>
            </Dialog>
            {/* It can be moved to another list of its group. */}
            <TodoDialog todo={open?.todo ?? null} groupId={open?.groupId ?? null} lists={lists.filter((one) => one.group.id === open?.groupId)} onClose={() => setOpen(null)} />
            <ImportDialog open={importing !== null} groupId={importing?.groupId ?? null} lists={importing?.lists} onClose={() => setImporting(null)} />
            <ListDialog shown={editing !== null && editing !== 'new' && editing.id === list?.id ? list : editing} groupId={list?.group?.id ?? groups[0]?.id ?? 0} groups={groups} onClose={() => setEditing(null)} />
        </>
    );
}

interface ChooseProps extends Pick<Props, 'group' | 'lists' | 'mineLeft'> {
    current: number | null;
    addressOf: (id: number | null) => string;
    onAdd?: () => void;
    onChosen: () => void;
}

/** Every list by name, where they are also put in order. */
function Choose({ group, lists, mineLeft, current, addressOf, onAdd, onChosen }: ChooseProps) {
    const t = useT();
    const groups = [...new Map(lists.map((one) => [one.group.id, one.group])).values()];
    const row = 'flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-2 text-left hover:bg-accent focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring';
    const choice = (id: number | null, name: string, left: number) => (
        <Link href={addressOf(id)} replace preserveScroll onSuccess={onChosen} aria-current={current === id ? 'page' : undefined} className={cn(row, current === id && 'bg-accent')}>
            <span className="min-w-0 wrap-anywhere">{name}</span>
            <span className="shrink-0 text-sm text-muted-foreground">{left === 0 ? '' : t(':count left', { count: left })}</span>
        </Link>
    );

    return (
        <>
            <DialogTitle asChild>
                <Heading as="h2" variant="group" className="mr-8">
                    {t('Lists')}
                </Heading>
            </DialogTitle>
            <div className="mt-3 space-y-4">
                {group === null && choice(null, t('Your to-dos'), mineLeft ?? 0)}
                {groups.map((one) => (
                    <GroupLists key={one.id} group={one} named={group === null} lists={lists.filter(({ group: { id } }) => id === one.id)}>
                        {(list) => choice(list.id, list.name, list.left)}
                    </GroupLists>
                ))}
                <div className="flex flex-wrap gap-2 border-t border-border pt-3">
                    {onAdd !== undefined && (
                        <Button variant="outline" onClick={onAdd}>
                            <ListPlus className="size-4" aria-hidden />
                            {t('Add a list')}
                        </Button>
                    )}
                    {group !== null && (
                        <Link href="/todo/own" className={buttonVariants({ variant: 'outline' })}>
                            {t('Your to-dos')}
                        </Link>
                    )}
                </div>
            </div>
        </>
    );
}

function GroupLists({ group, named, lists, children }: { group: GroupRef; named: boolean; lists: ListChoice[]; children: (list: ListChoice) => ReactNode }) {
    const t = useT();
    const [sorting, setSorting] = useState(false);
    // As it was put here, while the answers to that are still under way.
    const [put, setPut] = useState<number[]>([]);
    const placeOf = (id: number) => (put.includes(id) ? put.indexOf(id) : put.length);
    const rows = [...lists].sort((a, b) => placeOf(a.id) - placeOf(b.id));
    const reorder = useRef<HTMLButtonElement>(null);
    const save = useOrder(`/groups/${group.id}/todo/lists/order`, () => setPut([]), (ids) => (props) => {
        const all = (props as unknown as BoardProps).lists;
        const placed = ids.flatMap((id) => all.find((one) => one.id === id) ?? []);

        return { lists: all.map((one) => (ids.includes(one.id) ? placed.shift()! : one)) };
    });

    return (
        <section aria-label={named ? group.name : undefined}>
            {(named || lists.length > 1) && (
                <div className="flex min-h-11 items-center gap-1 pl-2">
                    <Heading as="h3" variant="minor" className="min-w-0 flex-1 truncate">
                        {named ? group.name : ''}
                    </Heading>
                    {lists.length > 1 &&
                        (sorting ? (
                            <Button
                                size="sm"
                                ref={focused}
                                onClick={() => {
                                    flushSync(() => setSorting(false));
                                    reorder.current?.focus();
                                }}
                            >
                                {t('Done')}
                            </Button>
                        ) : (
                            <button
                                ref={reorder}
                                type="button"
                                onClick={() => setSorting(true)}
                                aria-label={named ? t('Reorder the lists of :name', { name: group.name }) : t('Reorder')}
                                className="flex min-h-11 items-center gap-1 rounded-lg px-2 text-sm text-muted-foreground hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                <ArrowUpDown className="size-4" aria-hidden />
                                {t('Reorder')}
                            </button>
                        ))}
                </div>
            )}
            {sorting ? (
                <SortableList
                    items={rows}
                    nameOf={({ name }) => name}
                    onMove={(from, to) => {
                        const ids = rows.map(({ id }) => id);
                        ids.splice(to, 0, ...ids.splice(from, 1));
                        setPut(ids);
                        save(ids);
                    }}
                >
                    {({ name }, handle) => (
                        <div className="flex min-h-11 items-center gap-1 bg-background">
                            {handle}
                            <span className="min-w-0 flex-1 py-2 wrap-anywhere">{name}</span>
                        </div>
                    )}
                </SortableList>
            ) : (
                <ul>
                    {rows.map((one) => (
                        <li key={one.id}>{children(one)}</li>
                    ))}
                </ul>
            )}
        </section>
    );
}
