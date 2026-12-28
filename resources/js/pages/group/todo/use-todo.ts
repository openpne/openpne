import { router, usePage } from '@inertiajs/react';
import { useDateFormat } from '@/lib/use-date-format';
import type { MemberRef } from '@/pages/community/types';
import type { PageProps } from '@/types';
import type { Todo } from './types';

/** The late ones first, then by day, then what has none. */
export const byDue = (a: Todo, b: Todo): number => (a.due ?? '9').localeCompare(b.due ?? '9') || a.id - b.id;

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
const HOLDS = new Set(['lists', 'todos', 'assigned', 'free', 'own']);

export function useMe(): MemberRef {
    const user = usePage<PageProps>().props.auth.user!;

    return { id: user.id, name: user.name, imageUrl: user.imageUrl, avatarColor: user.avatarColor, isAi: user.isAi };
}

/** The site's day, as days are written on its clock. */
export const useToday = (): string => useDateFormat().siteDay(new Date().toISOString())!;

/** Not one after another as other visits are: a second tick must not stop the first. */
export function usePress(): { tick: (todo: Todo) => void; take: (todo: Todo) => void } {
    const me = useMe();
    const press = (url: string, data: Record<string, boolean>, id: number, change: Partial<Todo>) =>
        router.post(url, data, { async: true, preserveScroll: true, preserveState: true, optimistic: (props) => changed(props, id, () => change) });

    return {
        tick: (todo) => press(`/todo/${todo.id}/done`, { done: !todo.done }, todo.id, { done: !todo.done, doneBy: todo.done ? null : me }),
        take: (todo) => press(`/todo/${todo.id}/take`, {}, todo.id, { assignee: me }),
    };
}
