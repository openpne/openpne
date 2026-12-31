import { Check, UserPlus } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { cn } from '@/lib/utils';
import type { MemberRef } from '@/pages/community/types';
import { usePeople } from './assignee-select';
import type { Todo } from './types';
import { useMe, usePress } from './use-todo';

/** Who does it, on the row itself: a face, or a mark where nobody does. Pressed, one of the group is picked. */
export function PersonButton({ todo, groupId, className }: { todo: Todo; groupId: number; className: string }) {
    const t = useT();
    const me = useMe();
    const { assign } = usePress();
    const [open, setOpen] = useState(false);
    const [refused, setRefused] = useState<string | null>(null);
    const { assignee } = todo;
    const pick = (person: MemberRef | null) => {
        setOpen(false);
        if (person?.id !== assignee?.id) {
            assign(todo, person, (why) => {
                setRefused(why);
                setOpen(true);
            });
        }
    };

    return (
        // Modal, or the press that closes it would open the row it lands on.
        <Popover
            modal
            open={open}
            onOpenChange={(on) => {
                setOpen(on);
                setRefused(null);
            }}
        >
            <PopoverTrigger asChild>
                <button type="button" aria-label={`${t('Assigned to')}: ${assignee === null ? t('Nobody yet') : assignee.id === me.id ? t('You') : markedName(assignee.name, assignee.isAi, t)} (${todo.title})`} className={className}>
                    {assignee === null ? (
                        <span className="flex size-6 items-center justify-center rounded-full border border-dashed border-field-border text-muted-foreground">
                            <UserPlus className="size-3.5" aria-hidden />
                        </span>
                    ) : (
                        <Avatar id={assignee.id} name={assignee.name} src={assignee.imageUrl} color={assignee.avatarColor} isAi={assignee.isAi} size="xs" decorative />
                    )}
                </button>
            </PopoverTrigger>
            <PopoverContent align="end" aria-label={t('Assigned to')} className="max-h-80 w-64 overflow-y-auto">
                {refused !== null && (
                    <p role="alert" className="px-3 py-1 text-sm text-destructive">
                        {refused}
                    </p>
                )}
                <People groupId={groupId} assignee={assignee} onPick={pick} />
            </PopoverContent>
        </Popover>
    );
}

function People({ groupId, assignee, onPick }: { groupId: number; assignee: MemberRef | null; onPick: (person: MemberRef | null) => void }) {
    const t = useT();
    const me = useMe();
    const [name, setName] = useState('');
    const { found, large } = usePeople(groupId, name.trim());
    const listed = found?.people ?? [];
    const kept = assignee !== null && assignee.id !== me.id && name.trim() === '' && !listed.some(({ id }) => id === assignee.id) ? [assignee] : [];
    const choice = (key: number | string, picked: boolean, person: MemberRef | null, words: ReactNode) => (
        <li key={key}>
            <button type="button" aria-current={picked || undefined} onClick={() => onPick(person)} className={cn('flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none', person === null && 'text-muted-foreground')}>
                <span className="min-w-0 flex-1 wrap-anywhere">{words}</span>
                {picked && <Check className="size-4 shrink-0" aria-hidden />}
            </button>
        </li>
    );

    return (
        <>
            <ul>
                {choice('me', assignee?.id === me.id, me, t('You'))}
                {assignee !== null && choice('nobody', false, null, t('Put nobody in charge'))}
            </ul>
            {large && <Input className="my-1" value={name} onChange={(e) => setName(e.target.value)} aria-label={t('Find a member by name')} placeholder={t('Find a member by name')} autoComplete="off" />}
            <ul>
                {[...kept, ...listed].map((one) => choice(one.id, one.id === assignee?.id, { ...one, ...(one.id === assignee?.id ? assignee : { imageUrl: null, avatarColor: null }) }, markedName(one.name, one.isAi, t)))}
            </ul>
        </>
    );
}
