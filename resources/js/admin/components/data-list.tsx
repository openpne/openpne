import { router, usePage } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Columns3 } from 'lucide-react';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Pagination, type PaginationMeta } from '@/components/pagination';
import { SearchSubmitButton } from '@/components/search-submit-button';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { entriesPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Filter {
    name: string;
    label: string;
    /** Null for one set from a link only: it shows as a mark that clears it. */
    options: { value: string; label: string }[] | null;
}

/** App\Admin\Lists\AdminList::toProps() */
export interface ListProps<Row> {
    rows: Row[];
    meta: PaginationMeta;
    state: { q: string; sort: string; filters: Record<string, string> };
    filters: Filter[];
}

export interface Column<Row> {
    key: string;
    label: string;
    sortable?: boolean;
    /** Off until the administrator asks for it. */
    optional?: boolean;
    /** Short, such as a date: kept on one line in the table. */
    nowrap?: boolean;
    cell: (row: Row) => ReactNode;
    /** On a phone each row is a block: `title` heads it, `plain` goes without its label, and one with neither is labelled. */
    phone?: 'title' | 'plain';
}

interface Props<Row> {
    /** Names the list in what this browser remembers of its columns. */
    name: string;
    list: ListProps<Row>;
    columns: Column<Row>[];
    /** The words the search box asks for. */
    searchLabel: string;
    rowLabel: (row: Row) => string;
    rowActions?: (row: Row) => ReactNode;
    /** Shown while rows are chosen; those of other pages stay chosen until the search, a filter or the order changes. */
    bulkActions?: (ids: number[], clear: () => void) => ReactNode;
    maxChosen?: number;
}

/** What is chosen outlives the page of the list it was chosen on, but not the list. */
let kept: { list: string; path: string; ids: ReadonlySet<number> } | null = null;
router.on('navigate', () => {
    if (kept?.path !== window.location.pathname) {
        kept = null;
    }
});

export function DataList<Row extends { id: number }>(props: Props<Row>) {
    const { url } = usePage();

    return <Rows key={url} {...props} />;
}

function Rows<Row extends { id: number }>({ name, list, columns, searchLabel, rowLabel, rowActions, bulkActions, maxChosen = Infinity }: Props<Row>) {
    const t = useT();
    const listed = `${name} ${JSON.stringify(list.state)}`;
    const [chosen, setChosenState] = useState<ReadonlySet<number>>(() => (kept?.list === listed ? kept.ids : new Set()));
    useEffect(() => {
        if (kept?.list !== listed) {
            kept = null;
        }
    }, [listed]);
    const [hidden, setHidden] = useHiddenColumns(name, columns);
    const shown = columns.filter((column) => !hidden.includes(column.key));
    const ids = [...chosen];
    const full = chosen.size >= maxChosen;
    const allChosen = list.rows.length > 0 && list.rows.every((row) => chosen.has(row.id));

    const choose = (rows: Row[], on: boolean) => {
        const next = new Set(chosen);
        for (const { id } of rows) {
            if (!on) {
                next.delete(id);
            } else if (next.size < maxChosen) {
                next.add(id);
            }
        }
        kept = { list: listed, path: window.location.pathname, ids: next };
        setChosenState(next);
    };
    const clear = () => {
        kept = null;
        setChosenState(new Set());
    };
    const box = (row: Row) => (
        <Checkbox
            className="block size-5"
            checked={chosen.has(row.id)}
            disabled={full && !chosen.has(row.id)}
            aria-label={t('Select :name', { name: rowLabel(row) })}
            onChange={(event) => choose([row], event.target.checked)}
        />
    );
    const all = (
        <Checkbox
            className="block size-5"
            checked={allChosen}
            disabled={full && !allChosen}
            aria-label={t('Select all on this page')}
            onChange={(event) => choose(list.rows, event.target.checked)}
        />
    );

    return (
        <div className="space-y-3">
            <Controls list={list} columns={columns} searchLabel={searchLabel} hidden={hidden} setHidden={setHidden} />
            <Panel flush>
                {/* One bar whether or not rows are chosen, so choosing one does not move the list. */}
                <div className="flex min-h-14 flex-wrap items-center gap-3 border-b border-border px-4 py-2 text-sm">
                    {bulkActions && <label className="flex min-h-11 items-center gap-3 md:hidden">{all}</label>}
                    <p role="status" className="text-muted-foreground">
                        {ids.length > 0 ? t(':count selected', { count: ids.length }) : entriesPhrase(t, list.meta.total)}
                    </p>
                    {ids.length > 0 && bulkActions?.(ids, clear)}
                    {ids.length > 0 && (
                        <Button variant="ghost" size="sm" onClick={clear}>
                            {t('Clear All')}
                        </Button>
                    )}
                </div>
                {list.rows.length === 0 && <p className="px-4 py-10 text-center text-sm text-muted-foreground">{t('Nothing found.')}</p>}

                <div className={cn('relative overflow-x-auto max-md:hidden', list.rows.length === 0 && 'hidden')}>
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                {bulkActions && <th className="w-12 px-4">{all}</th>}
                                {shown.map((column) => (
                                    <HeadCell key={column.key} column={column} sort={list.state.sort} />
                                ))}
                                {rowActions && (
                                    <th className="w-14">
                                        <span className="sr-only">{t('Operations')}</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border">
                            {list.rows.map((row) => (
                                <tr key={row.id} className={cn('transition-colors hover:bg-muted/40', chosen.has(row.id) && 'bg-muted/60')}>
                                    {bulkActions && <td className="px-4">{box(row)}</td>}
                                    {shown.map((column) => (
                                        <td key={column.key} className={cn('h-14 px-3 py-2 break-words', column.nowrap && 'whitespace-nowrap')}>
                                            {column.cell(row) ?? <None />}
                                        </td>
                                    ))}
                                    {rowActions && <td className="pr-2 text-right">{rowActions(row)}</td>}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <ul className="divide-y divide-border md:hidden">
                    {list.rows.map((row) => (
                        <li key={row.id} className={cn('flex items-start gap-3 px-4 py-3 text-sm', chosen.has(row.id) && 'bg-muted/60')}>
                            {bulkActions && <div className="pt-0.5">{box(row)}</div>}
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                {shown.map((column) => {
                                    const cell = column.cell(row);

                                    return cell === null ? null : (
                                        <div
                                            key={column.key}
                                            className={cn('break-words', column.phone === 'title' ? '-order-1' : 'text-muted-foreground')}
                                        >
                                            {column.phone === undefined && `${column.label}: `}
                                            {cell}
                                        </div>
                                    );
                                })}
                            </div>
                            {rowActions?.(row)}
                        </li>
                    ))}
                </ul>
            </Panel>
            <Pagination meta={list.meta} />
        </div>
    );
}

const None = () => <span className="text-muted-foreground">-</span>;

/** The address with these changed, back at the first page. */
function visit(changes: Record<string, string>): void {
    const params = new URLSearchParams(window.location.search);
    params.delete('page');
    for (const [key, value] of Object.entries(changes)) {
        if (value === '') {
            params.delete(key);
        } else {
            params.set(key, value);
        }
    }
    router.get(window.location.pathname, Object.fromEntries(params), { preserveScroll: true });
}

function HeadCell<Row>({ column, sort }: { column: Column<Row>; sort: string }) {
    if (!column.sortable) {
        return <th className="px-3 font-normal whitespace-nowrap">{column.label}</th>;
    }
    const direction = sort === column.key ? 'ascending' : sort === `-${column.key}` ? 'descending' : undefined;
    const Arrow = direction === 'descending' ? ArrowDown : ArrowUp;

    return (
        <th aria-sort={direction} className="px-3 font-normal whitespace-nowrap">
            <button
                type="button"
                className="group inline-flex min-h-11 items-center gap-1 hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring"
                onClick={() => visit({ sort: direction === 'ascending' ? `-${column.key}` : column.key })}
            >
                {column.label}
                <Arrow className={cn('size-3.5', direction === undefined && 'opacity-0 group-hover:opacity-50')} aria-hidden />
            </button>
        </th>
    );
}

function Controls<Row>({
    list: { state, filters },
    columns,
    searchLabel,
    hidden,
    setHidden,
}: {
    list: ListProps<Row>;
    columns: Column<Row>[];
    searchLabel: string;
    hidden: string[];
    setHidden: (hidden: string[]) => void;
}) {
    const t = useT();
    const [search, setSearch] = useState(state.q);
    // With the words in the box, also when Enter was not pressed on them.
    const go = (changes: Record<string, string> = {}) => visit({ q: search.trim(), ...changes });

    return (
        <div className="flex flex-wrap items-center gap-2">
            <form
                role="search"
                className="relative w-full sm:w-72"
                onSubmit={(event: FormEvent) => {
                    event.preventDefault();
                    go();
                }}
            >
                <Input
                    type="search"
                    enterKeyHint="search"
                    variant="search"
                    aria-label={searchLabel}
                    placeholder={searchLabel}
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                />
                <SearchSubmitButton />
            </form>
            {filters.map(({ name, label, options }) => {
                const value = state.filters[name] ?? '';
                if (options === null) {
                    return value === '' ? null : (
                        <Button key={name} variant="secondary" size="sm" onClick={() => go({ [name]: '' })} title={t('Show all')}>
                            {label}: {value} ×
                        </Button>
                    );
                }

                return (
                    <Select key={name} aria-label={label} className="w-auto" value={value} onChange={(event) => go({ [name]: event.target.value })}>
                        <option value="">{`${label}: ${t('All')}`}</option>
                        {options.map((option) => (
                            <option key={option.value} value={option.value}>{`${label}: ${option.label}`}</option>
                        ))}
                    </Select>
                );
            })}
            {/* The table's headings do this where there is a table. */}
            <Select aria-label={t('Order')} className="w-auto md:hidden" value={state.sort} onChange={(event) => go({ sort: event.target.value })}>
                <option value="">{t('Order')}</option>
                {columns
                    .filter((column) => column.sortable)
                    .flatMap((column) => [
                        <option key={column.key} value={column.key}>{`${column.label} ↑`}</option>,
                        <option key={`-${column.key}`} value={`-${column.key}`}>{`${column.label} ↓`}</option>,
                    ])}
            </Select>
            <Popover>
                <PopoverTrigger asChild>
                    <Button variant="outline" className="sm:ml-auto">
                        <Columns3 className="size-4" aria-hidden />
                        {t('Columns')}
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" aria-label={t('Columns')}>
                    {columns
                        .filter((column) => column.phone !== 'title')
                        .map((column) => (
                            <label key={column.key} className="flex min-h-11 items-center gap-3 px-2 text-sm">
                                <Checkbox
                                    checked={!hidden.includes(column.key)}
                                    onChange={(event) =>
                                        setHidden(event.target.checked ? hidden.filter((key) => key !== column.key) : [...hidden, column.key])
                                    }
                                />
                                {column.label}
                            </label>
                        ))}
                </PopoverContent>
            </Popover>
        </div>
    );
}

/** Kept by the browser, as a way of looking at the list rather than a setting of the site. */
function useHiddenColumns<Row>(name: string, columns: Column<Row>[]): [string[], (hidden: string[]) => void] {
    const key = `openpne-admin-columns-${name}`;
    const [hidden, setHidden] = useState<string[]>(() => {
        try {
            const stored: unknown = JSON.parse(window.localStorage.getItem(key) ?? 'null');
            if (Array.isArray(stored)) {
                return stored.filter((item): item is string => typeof item === 'string');
            }
        } catch {
            // Unreadable or refused storage is the same as none.
        }

        return columns.filter((column) => column.optional).map((column) => column.key);
    });

    return [
        hidden,
        (next) => {
            setHidden(next);
            try {
                window.localStorage.setItem(key, JSON.stringify(next));
            } catch {
                // The choice then lasts as long as the page.
            }
        },
    ];
}
