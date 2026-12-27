import { useEffect, useSyncExternalStore } from 'react';
import { call, type CallGroup, type CallSnapshot } from './call';
import type { CallPerson } from './types';

export const useCall = (): CallSnapshot => useSyncExternalStore(call.subscribe, call.get);

interface Offered {
    group: CallGroup;
    people: CallPerson[];
}

let offered: Offered | null = null;
const listeners = new Set<() => void>();
const offer = (next: Offered | null) => {
    offered = next;
    listeners.forEach((listener) => listener());
};

/** The call that goes on in the talk on the screen, for the frame around it; null without one. */
export const useOfferedCall = (): Offered | null =>
    useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => offered,
    );

/** Tells the frame who is in the call of this talk, as last read. */
export function useOfferCall(group: CallGroup, people: CallPerson[] | null): void {
    const { id, name } = group;
    useEffect(() => {
        offer(people === null || people.length === 0 ? null : { group: { id, name }, people });
    }, [id, name, people]);
    useEffect(() => () => offer(null), []);
}
