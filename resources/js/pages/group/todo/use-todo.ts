import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { holdsUnsavedWriting } from '@/lib/unsaved-guard';
import { useDateFormat } from '@/lib/use-date-format';
import type { MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';
import type { Todo } from './types';

/**
 * The starred first. In each half the late ones, then by day, then what has none; a plain list shows no day and goes by none.
 * Then as they were put in order, the member's own first, whose order is not that of a list.
 */
export const inOrder =
    (plain = false) =>
    (a: Todo, b: Todo): number =>
        Number(b.starred) - Number(a.starred) ||
        (plain ? 0 : (a.due ?? '9').localeCompare(b.due ?? '9')) ||
        Number(a.listId !== null) - Number(b.listId !== null) ||
        a.position - b.position ||
        b.id - a.id;

/** The one to-do changed wherever it stands in what the page was sent, which a tick shows before it is answered. */
export function changed<T>(value: T, id: number, change: (todo: Todo) => Partial<Todo>): T {
    if (Array.isArray(value)) {
        return value.map((one: unknown) => changed(one, id, change)) as T;
    }
    if (value === null || typeof value !== 'object') {
        return value;
    }
    if ('id' in value && value.id === id && 'title' in value && 'listId' in value) {
        return { ...value, ...change(value as unknown as Todo) };
    }

    return Object.fromEntries(Object.entries(value).map(([key, held]) => [key, HOLDS.has(key) ? changed(held, id, change) : held])) as T;
}
const HOLDS = new Set(['list', 'mine', 'todos']);

/** Whether one is still to be done or was so on this visit. Ticked, it stays where it was, so that a slip is taken back with a second press. */
export function useStanding(todos: Todo[]): (todo: Todo) => boolean {
    const [seen, setSeen] = useState<ReadonlySet<number>>(new Set());
    const fresh = todos.filter(({ id, done }) => !done && !seen.has(id));
    if (fresh.length > 0) {
        setSeen(new Set([...seen, ...fresh.map(({ id }) => id)]));
    }

    return ({ id, done }) => !done || seen.has(id);
}

export function useMe(): MemberRef {
    const user = usePage<PageProps>().props.auth.user!;

    return { id: user.id, name: user.name, imageUrl: user.imageUrl, avatarColor: user.avatarColor, isAi: user.isAi };
}

/** The site's day, as days are written on its clock. */
export const useToday = (): string => useDateFormat().siteDay(new Date().toISOString())!;

interface Pressed {
    /** The page's props as they will be, shown at once. */
    then: (props: PageProps) => Partial<PageProps>;
    onRefused?: (why: string) => void;
    onSaved?: () => void;
    onFinish?: () => void;
}

/** Not one after another as other visits are: a second tick must not stop the first. */
function press(url: string, data: Parameters<typeof router.post>[1], { then, onRefused, onSaved, onFinish }: Pressed): void {
    // After an update of the site Inertia loads the page anew, but not for a visit of this kind, whose answer is then never shown.
    const off = router.on('location', ({ detail }) => {
        if (detail.versionChange) {
            window.location.reload();
        }
    });
    router.post(url, data, {
        async: true,
        preserveScroll: true,
        preserveState: true,
        optimistic: then,
        onSuccess: () => onSaved?.(),
        onError: (errors) => onRefused?.(Object.values(errors)[0] ?? ''),
        onFinish: () => {
            off();
            onFinish?.();
        },
    });
}

export function usePress(): {
    tick: (todo: Todo) => void;
    star: (todo: Todo) => void;
    assign: (todo: Todo, person: MemberRef | null, onRefused: (why: string) => void) => void;
} {
    const me = useMe();
    const of = (todo: Todo, change: Partial<Todo>): Pressed => ({ then: (props) => changed(props, todo.id, () => change) });

    return {
        tick: (todo) => press(`/todo/${todo.id}/done`, { done: !todo.done }, of(todo, { done: !todo.done, doneBy: todo.done ? null : me })),
        star: (todo) => press(`/todo/${todo.id}/star`, { starred: !todo.starred }, of(todo, { starred: !todo.starred })),
        assign: (todo, person, onRefused) =>
            // What nobody has is the first one's to take: whoever is a moment late is told so.
            person?.id === me.id && todo.assignee === null
                ? press(`/todo/${todo.id}/take`, {}, of(todo, { assignee: me }))
                : press(`/todo/${todo.id}/edit`, { assignee: person?.id ?? null }, { ...of(todo, { assignee: person }), onRefused }),
    };
}

/** For the control that takes the place of the one pressed, which a screen reader would be left without. */
export const focused = (control: HTMLElement | null): void => control?.focus();

/** An arrow key held down makes many orders a second, and a minute has room for 60. */
const ORDERS_MS = 1500;

/**
 * Each order says the whole, so of those made while one is being saved only the last is sent, and none can overtake another.
 * `onLost` is told that it was not saved, for the rows to go back to the order the site has.
 */
export function useOrder(url: string, onLost: () => void, then: (ids: number[]) => Pressed['then']): (ids: number[]) => void {
    const saving = useRef(false);
    const next = useRef<number[] | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const sentAt = useRef(0);
    const sendNext = (at?: 'once') => {
        window.clearTimeout(timer.current);
        const ids = next.current;
        if (saving.current || ids === null) {
            return;
        }
        const wait = at === 'once' ? 0 : sentAt.current + ORDERS_MS - Date.now();
        if (wait > 0) {
            timer.current = window.setTimeout(() => now.current(), wait);

            return;
        }
        next.current = null;
        saving.current = true;
        sentAt.current = Date.now();
        let saved = false;
        press(url, { ids }, {
            then: then(ids),
            onSaved: () => {
                saved = true;
            },
            onFinish: () => {
                saving.current = false;
                if (!saved) {
                    next.current = null;
                    onLost();
                }
                now.current(gone.current ? 'once' : undefined);
            },
        });
    };
    const now = useRef(sendNext);
    const gone = useRef(false);
    useEffect(() => {
        now.current = sendNext;
    });
    // Put away before the wait is over, the last order is sent at once.
    useEffect(() => {
        gone.current = false;

        return () => {
            gone.current = true;
            now.current('once');
        };
    }, []);

    return (ids) => {
        next.current = ids;
        sendNext();
    };
}

const ASKS_MS = 10_000;
/** A page left open on a computer is not looked at all day. */
const IDLE_MS = 5 * 60_000;
const ASKS_IDLE_MS = 60_000;

/**
 * Two members in a shop tick the same list. The page asks whether anything has changed, and only then reads itself again: the
 * question is a small one, and reading a page uses up what the next page is to be told.
 */
export function useOthersChanges(mark: string, asked: { group?: number; list?: number }, paused: boolean): void {
    const now = useRef({ mark, paused });
    useEffect(() => {
        now.current = { mark, paused };
    });
    const query = new URLSearchParams(Object.entries(asked).map(([key, value]) => [key, String(value)])).toString();
    useEffect(() => {
        const stop = new AbortController();
        const until = { signal: stop.signal };
        let timer: number | undefined;
        let writing = 0;
        let reading: (() => void) | null = null;
        let touchedAt = Date.now();
        const later = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(ask, Date.now() - touchedAt > IDLE_MS ? ASKS_IDLE_MS : ASKS_MS);
        };
        const held = () => writing > 0 || now.current.paused || document.visibilityState === 'hidden';
        const ask = async () => {
            if (held()) {
                later();

                return;
            }
            const before = now.current.mark;
            // Offline, signed out or no longer in the group: the next press says so.
            const answer = await fetch(`/todo/mark?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: AbortSignal.any([stop.signal, AbortSignal.timeout(ASKS_MS)]) }).catch(() => null);
            const found = answer?.ok ? ((await answer.json().catch(() => null)) as { mark: string | null } | null) : null;
            if (stop.signal.aborted || (answer !== null && [401, 403, 404, 419].includes(answer.status))) {
                return;
            }
            // Written meanwhile, the page has been told already, or is about to be. Of a list that is gone, what is being written for it is left to
            // the one who writes: sending it says so.
            if (found !== null && found.mark !== before && (found.mark !== null || !holdsUnsavedWriting()) && before === now.current.mark && !held()) {
                router.reload({
                    onCancelToken: ({ cancel }) => {
                        reading = cancel;
                    },
                    onHttpException: () => false,
                    onNetworkError: () => false,
                    onFinish: () => {
                        reading = null;
                    },
                });
            }
            later();
        };
        // What was read before a press would take the press back on the screen.
        const offs = [
            router.on('start', ({ detail: { visit } }) => {
                if (visit.method !== 'get') {
                    writing++;
                    reading?.();
                }
            }),
            router.on('finish', ({ detail: { visit } }) => {
                if (visit.method !== 'get') {
                    writing--;
                }
            }),
            // Drawn from the site as it was before its update, the page can read nothing any more.
            router.on('location', ({ detail }) => {
                if (detail.versionChange && reading !== null && !holdsUnsavedWriting()) {
                    window.location.reload();
                }
            }),
        ];
        const touched = () => {
            touchedAt = Date.now();
        };
        window.addEventListener('pointerdown', touched, until);
        window.addEventListener('keydown', touched, until);
        document.addEventListener(
            'visibilitychange',
            () => {
                if (document.visibilityState === 'visible') {
                    touched();
                    window.clearTimeout(timer);
                    void ask();
                }
            },
            until,
        );
        later();

        return () => {
            stop.abort();
            window.clearTimeout(timer);
            offs.forEach((off) => off());
        };
    }, [query]);
}
