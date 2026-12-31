import { router } from '@inertiajs/react';
import { ArrowUpDown, ChevronDown, Pencil } from 'lucide-react';
import { type ClipboardEvent, type ComponentProps, type FormEvent, useId, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { SortableList } from '@/components/sortable-list';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { cn } from '@/lib/utils';
import { AssigneeSelect } from './assignee-select';
import { linesOf, type Row } from './read-import';
import { readTodo } from './read-todo';
import { TodoRow, useDueWords } from './todo-row';
import type { OpenList, Todo } from './types';
import { changed, focused, inOrder, useOrder, usePress, useStanding, useToday } from './use-todo';

interface Props {
    list: OpenList;
    /** On the page of no group its name stands beside that of the list. */
    groupSaid: boolean;
    sorting: boolean;
    onSort: (on: boolean) => void;
    onOpen: (todo: Todo) => void;
    /** None for what the member has to do, which is no list to be renamed. */
    onEdit?: () => void;
}

/** The list that is open. */
export function ListCard({ list, groupSaid, sorting, onSort, onOpen, onEdit }: Props) {
    const t = useT();
    const standing = useStanding(list.todos);
    const here = list.todos.filter(standing);
    const lines = [...here].sort(inOrder(list.plain));
    const past = list.todos.filter((one) => !standing(one));
    // A message in the talk leads to what was made of it, done or not.
    const [showsDone, setShowsDone] = useState(() => past.some(({ id }) => window.location.hash === `#todo-${id}`));
    const pastCount = list.doneCount - here.filter(({ done }) => done).length;
    const reorder = useRef<HTMLButtonElement>(null);
    const open = lines.filter(({ done }) => !done);
    const says = [list.todos.length === 0 ? '' : open.length === 0 ? t('All done') : t(':count left', { count: open.length }), groupSaid ? (list.group?.name ?? '') : ''].filter((one) => one !== '');
    const quiet = 'flex min-h-11 items-center rounded-lg text-muted-foreground hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

    return (
        <section aria-labelledby="todo-list-name">
            <div className="mt-3 mb-1 flex min-h-11 items-center gap-x-2 px-1">
                <div className="min-w-0 flex-1 sm:flex sm:items-baseline sm:gap-2">
                    <Heading as="h2" variant="section" id="todo-list-name" className="min-w-0 wrap-anywhere">
                        {list.name}
                    </Heading>
                    {says.length > 0 && <p className="min-w-0 truncate text-sm text-muted-foreground">{says.join(t(', '))}</p>}
                </div>
                {!sorting && runs(open, list).some((run, at, all) => at > 0 && run === all[at - 1]) && (
                    <button ref={reorder} type="button" onClick={() => onSort(true)} className={cn(quiet, 'shrink-0 gap-1 px-2 text-sm')}>
                        <ArrowUpDown className="size-4" aria-hidden />
                        {t('Reorder')}
                    </button>
                )}
                {!sorting && onEdit !== undefined && (
                    <button type="button" onClick={onEdit} aria-label={t('Edit the list :name', { name: list.name })} className={cn(quiet, 'size-11 shrink-0 justify-center')}>
                        <Pencil className="size-4" aria-hidden />
                    </button>
                )}
            </div>
            <Panel flush>
                {sorting ? (
                    <SortRows
                        list={list}
                        open={open}
                        onDone={() => {
                            flushSync(() => onSort(false));
                            reorder.current?.focus();
                        }}
                    />
                ) : (
                    <>
                        <div className="border-b border-border">
                            <AddLine list={list} past={past} />
                        </div>
                        <List>
                            {lines.map((one) => (
                                <TodoRow key={one.id} todo={one} groupId={list.group?.id ?? null} plain={list.plain} onOpen={() => onOpen(one)} />
                            ))}
                            {lines.length === 0 && <li className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{list.id === null ? t('You have nothing to do.') : t('Nothing is left on this list.')}</li>}
                            {past.length > 0 && (
                                <li>
                                    <button type="button" aria-expanded={showsDone} onClick={() => setShowsDone((on) => !on)} className="flex min-h-11 w-full items-center gap-2 px-4 text-sm text-muted-foreground hover:bg-muted/40 sm:px-5">
                                        <ChevronDown className={cn('size-4 transition-transform', !showsDone && '-rotate-90')} aria-hidden />
                                        {pastCount > past.length ? t('Done: the latest :shown of :count', { shown: past.length, count: pastCount }) : t('Done: :count', { count: past.length })}
                                    </button>
                                </li>
                            )}
                            {showsDone && past.map((one) => <TodoRow key={one.id} todo={one} groupId={list.group?.id ?? null} plain={list.plain} onOpen={() => onOpen(one)} />)}
                        </List>
                    </>
                )}
            </Panel>
        </section>
    );
}

/** What stands together: a star and a day come before the order, and of what the member has to do only their own can be put in one. */
const runs = (todos: Todo[], list: OpenList): string[] => todos.map((one) => (list.id === null && one.listId !== null ? `#${one.id}` : `${one.starred} ${list.plain ? '' : one.due}`));

function SortRows({ list, open, onDone }: { list: OpenList; open: Todo[]; onDone: () => void }) {
    const t = useT();
    const words = useDueWords();
    const mine = open.filter(({ listId }) => list.id !== null || listId === null);
    // As it was put here, while the answers to that are still under way. What has come since stands where it was sent.
    const [put, setPut] = useState<number[] | null>(null);
    const rows = put === null ? mine : [...mine.filter(({ id }) => !put.includes(id)), ...put.flatMap((id) => mine.find((one) => one.id === id) ?? [])];
    const kinds = runs(rows, list);
    const save = useOrder(list.id === null ? '/todo/order' : `/groups/${list.group!.id}/todo/lists/${list.id}/order`, () => setPut(null), (ids) => (props) => ids.reduce((so, id, at) => changed(so, id, () => ({ position: at + 1 })), props));

    return (
        <>
            <div className="flex items-center gap-3 border-b border-border bg-muted/50 px-4 py-2 sm:px-5">
                <p className="min-w-0 flex-1 text-sm">{list.plain ? t('Drag the handles. The starred stand first.') : t('Drag the handles. The starred stand first, then those with a day.')}</p>
                <Button size="sm" ref={focused} className="shrink-0" onClick={onDone}>
                    {t('Done')}
                </Button>
            </div>
            <SortableList
                items={rows}
                nameOf={({ title }) => title}
                reach={(from) => [kinds.indexOf(kinds[from]!), kinds.lastIndexOf(kinds[from]!)]}
                onMove={(from, to) => {
                    const ids = rows.map(({ id }) => id);
                    ids.splice(to, 0, ...ids.splice(from, 1));
                    setPut(ids);
                    save(ids);
                }}
            >
                {({ title, due, starred }, handle) => (
                    <div className="flex min-h-12 items-center gap-2 px-2 sm:px-3">
                        {handle}
                        <span className="min-w-0 flex-1 py-2 wrap-anywhere">{title}</span>
                        <span className="shrink-0 text-xs text-muted-foreground">{[starred ? t('Star') : '', list.plain || due === null ? '' : t('By :day', { day: words(due) })].filter((one) => one !== '').join(' ')}</span>
                    </div>
                )}
            </SortableList>
        </>
    );
}

interface Written {
    line: string;
    who: Who;
    /** Several where they were pasted at once. */
    rows: Pick<Row, 'title' | 'note' | 'due' | 'done'>[];
}

interface Who {
    id: string;
    person: ComponentProps<typeof AssigneeSelect>['current'];
}
const NOBODY: Who = { id: '', person: null };

const SUGGESTED = 8;

/**
 * Above the list, where what is added stands first. The day is read from the line, and said before it is sent. The field is free for the next line at
 * once: on a slow connection the answer comes after it has been written, and the two would run together.
 */
function AddLine({ list, past }: { list: OpenList; /** What was done before the page was opened. */ past: Todo[] }) {
    const t = useT();
    const { tick } = usePress();
    const groupId = list.group?.id ?? null;
    const id = useId();
    const today = useToday();
    const words = useDueWords();
    const field = useRef<HTMLInputElement>(null);
    const [line, setLine] = useState('');
    const [who, setWho] = useState(NOBODY);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // Sent one after another, for the list to have them in the order they were written. The answers read the ref.
    const [waiting, setWaiting] = useState<readonly Written[]>([]);
    const queue = useRef(waiting);
    const cameBack = useRef(false);
    const updated = useRef(false);
    const wait = (lines: readonly Written[]) => {
        queue.current = lines;
        setWaiting(lines);
    };
    useUnsavedGuard(line.trim() !== '' || waiting.length > 0);
    // Once shown they stay: going with the focus, they would move the rows from under the finger that ticks one.
    const [suggests, setSuggests] = useState(false);
    const read = list.plain ? { title: line.trim(), due: null } : readTodo(line, today);

    const sendNext = () => {
        const first = queue.current[0];
        if (first === undefined) {
            // Drawn first, so that leaving is asked about for what is in the field alone.
            flushSync(() => setSending(false));
            if (updated.current) {
                window.location.reload();
            }

            return;
        }
        let saved = false;
        setSending(true);
        setError(null);
        // As in usePress(): the site was updated, so what was saved is not shown. The rest is saved before the page is loaded anew.
        const off = router.on('location', ({ detail }) => {
            if (detail.versionChange) {
                saved = updated.current = true;
            }
        });
        const one = first.rows.length === 1 ? first.rows[0]! : null;
        const [url, sent] = one === null ? ['/import', { list: list.id, todos: first.rows.map(({ title, note, due, done }) => ({ title, note, due, done })) }] : ['', { list: list.id, title: one.title, due: one.due, assignee: first.who.id === '' ? null : Number(first.who.id) }];
        router.post(`${groupId === null ? '' : `/groups/${groupId}`}/todo${url}`, sent, {
            // Another list's line, or the form of a to-do, would stop it otherwise.
            async: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                saved = true;
            },
            onError: (errors) => {
                setError(Object.values(errors)[0] ?? null);
                // Refused, several do not go back into one field; they can be pasted again.
                if (one === null) {
                    wait(queue.current.slice(1));
                }
            },
            onFinish: () => {
                off();
                if (saved) {
                    wait(queue.current.slice(1));
                    sendNext();

                    return;
                }
                // Back to where it can be put right, unless the next is being written there: then it is sent again with that one.
                // Drawn at once, or a key pressed meanwhile would write over it.
                flushSync(() => {
                    setSending(false);
                    if (field.current?.value.trim() === '' && one !== null && queue.current[0] === first) {
                        cameBack.current = true;
                        wait(queue.current.slice(1));
                        setLine(first.line);
                        setWho(first.who);
                    }
                });
            },
        });
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (read.title !== '') {
            const written = { line, who, rows: [{ title: read.title, note: null, due: read.due, done: false }] };
            wait(cameBack.current ? [written, ...queue.current] : [...queue.current, written]);
            cameBack.current = false;
            setLine('');
            setWho(NOBODY);
        }
        field.current?.focus();
        if (!sending) {
            sendNext();
        }
    };

    /** A field of one line runs them together: a list copied from a message is one to-do for each. */
    const paste = (event: ClipboardEvent<HTMLInputElement>) => {
        const { selectionStart, selectionEnd, value } = event.currentTarget;
        const rows = linesOf(value.slice(0, selectionStart ?? 0) + event.clipboardData.getData('text') + value.slice(selectionEnd ?? value.length), today, !list.plain);
        if (rows.length < 2) {
            return;
        }
        event.preventDefault();
        wait([...queue.current, { line: '', who: NOBODY, rows }]);
        cameBack.current = false;
        setLine('');
        setWho(NOBODY);
        if (!sending) {
            sendNext();
        }
    };
    const open = new Set(list.todos.filter(({ done }) => !done).map(({ title }) => title));
    const again = list.plain ? past.filter(({ title }, at) => !open.has(title) && title.toLowerCase().includes(line.trim().toLowerCase()) && past.findIndex((one) => one.title === title) === at).slice(0, SUGGESTED) : [];

    return (
        <form onSubmit={submit} onFocus={() => setSuggests(true)} className="flex flex-col gap-2 px-4 py-3 sm:px-5">
            <div className="flex gap-2">
                <Input
                    ref={field}
                    value={line}
                    onPaste={paste}
                    onChange={(e) => {
                        setLine(e.target.value);
                        // The field of who does it goes with the line.
                        if (e.target.value.trim() === '') {
                            setWho(NOBODY);
                        }
                    }}
                    aria-label={t('Add to :name', { name: list.name })}
                    aria-describedby={`${id}-read`}
                    aria-invalid={error !== null || undefined}
                    placeholder={list.plain ? t('e.g. Milk') : t('e.g. by 1/9 Book the hall')}
                    maxLength={200}
                    autoComplete="off"
                    enterKeyHint="done"
                    className="min-w-0 flex-1"
                />
                {/* A press on it leaves the keyboard up for the next. */}
                <Button type="submit" onMouseDown={(event) => event.preventDefault()} disabled={read.title === '' && (sending || waiting.length === 0)}>
                    {t('Add')}
                </Button>
            </div>
            {!list.plain && (
                <div className={cn('flex flex-wrap items-center gap-x-4 gap-y-2 text-sm', line.trim() === '' && 'sr-only')}>
                    <span id={`${id}-read`} aria-live="polite">
                        {line.trim() === '' ? null : read.due === null ? <span className="text-muted-foreground">{t('No day')}</span> : t('By :day', { day: words(read.due) })}
                    </span>
                    {groupId !== null && line.trim() !== '' && (
                        <label className="flex min-w-0 flex-wrap items-center gap-2 text-muted-foreground">
                            {t('Assigned to')}
                            <AssigneeSelect groupId={groupId} size="compact" className="w-auto min-w-0" value={who.id} current={who.person} onChange={(id, person) => setWho({ id, person })} />
                        </label>
                    )}
                </div>
            )}
            {open.has(read.title) && <p className="text-sm">{t('":title" is on the list already.', { title: read.title })}</p>}
            {error !== null && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
            {suggests && again.length > 0 && (
                <div role="group" aria-label={t('Had before')} className="flex flex-wrap items-center gap-1.5">
                    <span className="mr-1 text-xs text-muted-foreground" aria-hidden>
                        {t('Had before')}
                    </span>
                    {again.map((one) => (
                        <button
                            key={one.id}
                            type="button"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={(event) => {
                                // The second click of a double click would put another on the list.
                                if (event.detail < 2) {
                                    tick(one);
                                    setLine('');
                                }
                            }}
                            className="min-h-9 max-w-full truncate rounded-full border border-border bg-card px-3 text-sm hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {one.title}
                        </button>
                    ))}
                </div>
            )}
            {waiting.length > 0 && (
                <ul className="space-y-2 pt-1 text-muted-foreground">
                    {waiting
                        .flatMap(({ rows }) => rows)
                        .map(({ title }, at) => (
                            <li key={at} className="wrap-anywhere">
                                {title}
                            </li>
                        ))}
                </ul>
            )}
        </form>
    );
}
