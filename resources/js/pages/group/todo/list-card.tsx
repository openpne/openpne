import { router } from '@inertiajs/react';
import { ChevronDown, Pencil } from 'lucide-react';
import { type ComponentProps, type FormEvent, useId, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { cn } from '@/lib/utils';
import { AssigneeSelect } from './assignee-select';
import { readTodo } from './read-todo';
import { TodoRow, useDueWords } from './todo-row';
import type { Todo, TodoList } from './types';
import { inOrder, useStanding, useToday } from './use-todo';

interface Props {
    /** `id` is null for the member's own. */
    list: Omit<TodoList, 'id'> & { id: number | null };
    groupId: number | null;
    onOpen: (todo: Todo) => void;
    onEdit?: () => void;
}

export function ListCard({ list, groupId, onOpen, onEdit }: Props) {
    const t = useT();
    const standing = useStanding(list.todos);
    const here = list.todos.filter(standing);
    const lines = list.plain ? [...here].sort((a, b) => Number(b.starred) - Number(a.starred) || a.id - b.id) : [...here].sort(inOrder);
    const past = list.todos.filter((one) => !standing(one));
    // A message in the talk leads to what was made of it, done or not.
    const [showsDone, setShowsDone] = useState(() => past.some(({ id }) => window.location.hash === `#todo-${id}`));
    const pastCount = list.doneCount - here.filter(({ done }) => done).length;
    const left = list.todos.filter(({ done }) => !done).length;

    return (
        <section className="pt-2">
            <div className="mb-2 flex items-center gap-x-2 px-1">
                <Heading as="h2" variant="section" className="min-w-0 wrap-anywhere">
                    {list.name}
                </Heading>
                <span className="shrink-0 text-sm text-muted-foreground">{list.id === null ? t('Only you see these') : list.todos.length === 0 ? '' : left === 0 ? t('All done') : t(':count left', { count: left })}</span>
                {onEdit !== undefined && (
                    <button
                        type="button"
                        onClick={onEdit}
                        aria-label={t('Edit the list :name', { name: list.name })}
                        className="ml-auto flex size-9 shrink-0 items-center justify-center rounded-full text-muted-foreground hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <Pencil className="size-4" aria-hidden />
                    </button>
                )}
            </div>
            <Panel flush>
                <List>
                    {lines.map((one) => (
                        <TodoRow key={one.id} todo={one} plain={list.plain} onOpen={() => onOpen(one)} />
                    ))}
                    <li>
                        <AddLine list={list} groupId={groupId} />
                    </li>
                    {past.length > 0 && (
                        <li>
                            <button type="button" aria-expanded={showsDone} onClick={() => setShowsDone((on) => !on)} className="flex min-h-11 w-full items-center gap-2 px-4 text-sm text-muted-foreground hover:bg-muted/40 sm:px-5">
                                <ChevronDown className={cn('size-4 transition-transform', !showsDone && '-rotate-90')} aria-hidden />
                                {pastCount > past.length ? t('Done: the latest :shown of :count', { shown: past.length, count: pastCount }) : t('Done: :count', { count: past.length })}
                            </button>
                        </li>
                    )}
                    {showsDone && past.map((one) => <TodoRow key={one.id} todo={one} plain={list.plain} onOpen={() => onOpen(one)} />)}
                </List>
            </Panel>
        </section>
    );
}

interface Written {
    line: string;
    title: string;
    due: string | null;
    who: Who;
}

interface Who {
    id: string;
    person: ComponentProps<typeof AssigneeSelect>['current'];
}
const NOBODY: Who = { id: '', person: null };

/**
 * The last row of a list. The day is read from the line, and said before it is sent. The field is free for the next line at
 * once: on a slow connection the answer comes after it has been written, and the two would run together.
 */
function AddLine({ list, groupId }: Pick<Props, 'list' | 'groupId'>) {
    const t = useT();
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
        router.post(groupId === null ? '/todo' : `/groups/${groupId}/todo`, { list: list.id, title: first.title, due: first.due, assignee: first.who.id === '' ? null : Number(first.who.id) }, {
            // Another list's line, or the form of a to-do, would stop it otherwise.
            async: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                saved = true;
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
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
                    if (field.current?.value.trim() === '') {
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
            const written = { line, title: read.title, due: read.due, who };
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

    return (
        <form onSubmit={submit} className="space-y-2 px-4 py-3 sm:px-5">
            {waiting.length > 0 && (
                <ul className="space-y-2 text-muted-foreground">
                    {waiting.map(({ title }, at) => (
                        <li key={at} className="wrap-anywhere">
                            {title}
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex gap-2">
                <Input
                    ref={field}
                    value={line}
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
                <Button type="submit" disabled={read.title === '' && (sending || waiting.length === 0)}>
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
            {error !== null && (
                <p role="alert" className="text-xs text-destructive">
                    {error}
                </p>
            )}
        </form>
    );
}
