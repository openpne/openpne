import { useEffect, useState } from 'react';

const COARSE_QUERY = '(pointer: coarse)';

/** The same as {@link useCoarsePointer}, asked once at the moment of an event. */
export function hasCoarsePointer(): boolean {
    return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(COARSE_QUERY).matches;
}

/** Whether the primary pointer is a finger; false where the query cannot be asked. */
export function useCoarsePointer(): boolean {
    const [coarse, setCoarse] = useState(hasCoarsePointer);

    useEffect(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return;
        }
        const mql = window.matchMedia(COARSE_QUERY);
        const onChange = () => setCoarse(mql.matches);
        onChange();
        mql.addEventListener('change', onChange);

        return () => mql.removeEventListener('change', onChange);
    }, []);

    return coarse;
}
