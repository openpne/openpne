import { type ComponentProps, type KeyboardEvent, useEffect, useState } from 'react';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useMe } from './use-todo';

interface Found {
    people: { id: number; name: string; isAi: boolean }[];
    /** Of a large group some are left out until a part of the name is written. */
    more: boolean;
}

const SEARCH_AFTER_MS = 300;

/** `large` once they were too many to list, for a field to find one by name, which stays while it narrows them. */
export function usePeople(groupId: number, name: string): { found: Found | null; large: boolean } {
    const [found, setFound] = useState<Found | null>(null);
    const [large, setLarge] = useState(false);
    if (found?.more && !large) {
        setLarge(true);
    }
    useEffect(() => {
        const stop = new AbortController();
        const timer = setTimeout(
            () =>
                fetch(`/groups/${groupId}/todo/people?q=${encodeURIComponent(name)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop.signal })
                    .then((answer) => (answer.ok ? (answer.json() as Promise<Found>) : null))
                    .then((answer) => answer !== null && setFound(answer))
                    // Offline the member can still be put in charge themselves, or nobody.
                    .catch(() => {}),
            name === '' ? 0 : SEARCH_AFTER_MS,
        );

        return () => {
            clearTimeout(timer);
            stop.abort();
        };
    }, [groupId, name]);

    return { found, large };
}

/** Enter here is for the search, and would send the form around it. */
const stay = (event: KeyboardEvent) => event.key === 'Enter' && event.preventDefault();

type Props = Omit<ComponentProps<typeof Select>, 'value' | 'onChange' | 'children'> & {
    groupId: number;
    value: string;
    /** Who has it now, named even where the list does not reach them. */
    current?: { id: number; name: string; isAi: boolean } | null;
    /** With who that is, for a form that draws this anew and must still name them. */
    onChange: (id: string, person: Found['people'][number] | null) => void;
};

/** Who does it. The members are asked for once this is drawn. */
export function AssigneeSelect({ groupId, value, current = null, onChange, ...select }: Props) {
    const t = useT();
    const me = useMe();
    const [name, setName] = useState('');
    const [picked, setPicked] = useState(current);
    const { found, large } = usePeople(groupId, name.trim());
    const listed = found?.people ?? [];
    const kept = picked !== null && String(picked.id) === value && picked.id !== me.id && !listed.some(({ id }) => id === picked.id) ? [picked] : [];

    return (
        <>
            <Select
                {...select}
                value={value}
                onChange={(e) => {
                    const person = [...kept, ...listed].find(({ id }) => String(id) === e.target.value) ?? null;
                    setPicked(person);
                    onChange(e.target.value, person);
                }}
            >
                <option value="">{t('Not decided yet')}</option>
                <option value={me.id}>{t('You')}</option>
                {[...kept, ...listed].map((one) => (
                    <option key={one.id} value={one.id}>
                        {markedName(one.name, one.isAi, t)}
                    </option>
                ))}
            </Select>
            {large && <Input className="mt-2" value={name} onChange={(e) => setName(e.target.value)} onKeyDown={stay} aria-label={t('Find a member by name')} placeholder={t('Find a member by name')} autoComplete="off" />}
        </>
    );
}
