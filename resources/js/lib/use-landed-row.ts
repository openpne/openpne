import { useEffect, useState } from 'react';

const HIGHLIGHT_MS = 2_000;

/** The value for as long as a reader needs to find the row it names, once. */
export function useBriefly<T>(value: T | null): T | null {
    const [shown, setShown] = useState(value);
    useEffect(() => {
        const timer = setTimeout(() => setShown(null), HIGHLIGHT_MS);

        return () => clearTimeout(timer);
    }, []);

    return shown;
}

/** The element id that the address the page was opened at names after its `#`, briefly. */
export function useLandedRow(): string | null {
    return useBriefly(typeof window === 'undefined' ? null : window.location.hash.slice(1) || null);
}
