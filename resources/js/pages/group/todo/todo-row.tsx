import { Check, Hand, Star } from 'lucide-react';
import { Avatar } from '@/components/avatar';
import { Button } from '@/components/ui/button';
import { daysLatePhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { MemberRef } from '@/pages/community/types';
import { daysBetween } from '../calendar/days';
import type { Todo } from './types';
import { useMe, usePress, useToday } from './use-todo';

/** A day more than half a year off is named with its year. */
const FAR = 183;

export function useDueWords(): (day: string) => string {
    const date = useDateFormat();
    const today = useToday();

    return (day) => (Math.abs(daysBetween(today, day)) > FAR ? date.civilDate(day, true) : date.civilDayUnder(day, day.slice(0, 4)));
}

function Due({ day, done }: { day: string; done: boolean }) {
    const t = useT();
    const words = t('By :day', { day: useDueWords()(day) });
    const left = daysBetween(useToday(), day);
    if (done || left > 1) {
        return <span>{words}</span>;
    }
    if (left < 0) {
        return (
            <span className="text-destructive">
                {words} <span className="ml-1">{daysLatePhrase(t, -left)}</span>
            </span>
        );
    }

    return (
        <span className="text-foreground">
            {words} <span className="ml-1">{left === 0 ? t('Today') : t('Tomorrow')}</span>
        </span>
    );
}

/**
 * The second press of a double one lands on what has come in its place, which is the row itself where the button to take it
 * was, or another row where a star has moved one: so the rows share this.
 */
const DOUBLE_PRESS_MS = 600;
let pressedAt = Number.NEGATIVE_INFINITY;

function Person({ person }: { person: MemberRef }) {
    const t = useT();
    const mine = person.id === useMe().id;

    return (
        <span className="inline-flex min-w-0 items-center gap-1">
            <Avatar id={person.id} name={person.name} src={person.imageUrl} color={person.avatarColor} isAi={person.isAi} size="xs" decorative />
            <span className="truncate">{mine ? t('You') : person.name}</span>
        </span>
    );
}

function Tick({ todo, onPress }: { todo: Todo; onPress: () => void }) {
    const t = useT();

    return (
        <button
            type="button"
            role="checkbox"
            aria-checked={todo.done}
            aria-label={t('Done: :title', { title: todo.title })}
            // The second click of a double click would take the tick back.
            onClick={(event) => event.detail < 2 && onPress()}
            className="group/tick relative z-10 -my-2.5 -ml-2.5 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            <span className={cn('flex size-6 items-center justify-center rounded-full border-2 transition-colors', todo.done ? 'border-primary bg-primary text-primary-foreground' : 'border-field-border bg-field group-hover/tick:border-link')}>
                {todo.done && <Check className="size-4" strokeWidth={3} aria-hidden />}
            </span>
        </button>
    );
}

function StarButton({ todo, onPress }: { todo: Todo; onPress: () => void }) {
    const t = useT();

    return (
        <button
            type="button"
            aria-pressed={todo.starred}
            aria-label={t('Star: :title', { title: todo.title })}
            // The second click of a double click would take the star back.
            onClick={(event) => {
                if (event.detail < 2) {
                    pressedAt = event.timeStamp;
                    onPress();
                }
            }}
            className="group/star relative z-10 -my-2.5 -mr-2.5 -ml-1.5 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            <Star className={cn('size-5 text-muted-foreground transition-colors group-hover/star:text-foreground', todo.starred && 'fill-warning')} aria-hidden />
        </button>
    );
}

interface RowProps {
    todo: Todo;
    /** On a list without people and days. */
    plain?: boolean;
    /** Under a heading that says who is in charge. */
    personSaid?: boolean;
    onOpen: () => void;
}

/** One line of a list. The tick is a control of its own, and the rest of the row opens it. */
export function TodoRow({ todo, plain = false, personSaid = false, onOpen }: RowProps) {
    const t = useT();
    const { tick, take, star } = usePress();
    const me = useMe();
    const free = !plain && !todo.done && todo.assignee === null && todo.listId !== null;

    return (
        <li id={`todo-${todo.id}`} className="relative flex scroll-mt-24 min-h-12 items-center gap-1.5 px-4 py-2.5 transition-colors hover:bg-muted/40 sm:px-5">
            <Tick todo={todo} onPress={() => tick(todo)} />
            <div className="min-w-0 flex-1">
                <button
                    type="button"
                    onClick={(event) => event.timeStamp - pressedAt > DOUBLE_PRESS_MS && onOpen()}
                    className="block w-full cursor-pointer text-left after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-ring">
                    <span className={cn('wrap-anywhere', todo.done && 'text-muted-foreground line-through')}>{todo.title}</span>
                </button>
                {/* The height of a face, so that the row does not jump when a tick puts words in its place. */}
                <div className="mt-0.5 flex min-h-6 flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-muted-foreground empty:hidden">
                    {!plain && todo.due !== null && <Due day={todo.due} done={todo.done} />}
                    {!plain && todo.listId !== null && todo.done && todo.doneBy !== null && <span className="wrap-anywhere">{todo.doneBy.id === me.id ? t('Done by you') : t('Done by :name', { name: todo.doneBy.name })}</span>}
                    {!plain && !personSaid && !todo.done && todo.assignee !== null && <Person person={todo.assignee} />}
                    {free && <span>{t('Nobody yet')}</span>}
                    {todo.group !== null && <span className="min-w-0 truncate">{todo.group.name}</span>}
                </div>
            </div>
            {free && (
                <Button variant="outline" size="sm" className="relative z-10 shrink-0" aria-label={t('I will do it: :title', { title: todo.title })} onClick={(event) => {
                        pressedAt = event.timeStamp;
                        take(todo);
                    }}>
                    {/* On a phone the title needs the room. */}
                    <Hand className="hidden size-4 sm:block" aria-hidden />
                    {t('I will do it')}
                </Button>
            )}
            {/* Of what is done nothing comes first any more; a star it has can still be taken off. */}
            {(!todo.done || todo.starred) && <StarButton todo={todo} onPress={() => star(todo)} />}
        </li>
    );
}
