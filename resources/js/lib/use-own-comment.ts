import { type RefObject, useLayoutEffect, useReducer } from 'react';

/**
 * Brings a member who has commented to their own words: the last row, as a comment form's answer is the newest page
 * and every list reads oldest first. Call the returned function once the comment is taken, and send the form with
 * `preserveScroll`, or Inertia goes to the top of the page afterwards.
 */
export function useOwnComment(rows: RefObject<HTMLElement | null>): () => void {
    const [written, countWritten] = useReducer((count: number) => count + 1, 0);
    // Not in the callback: the answer's rows are drawn after it, together with this.
    useLayoutEffect(() => {
        if (written > 0) {
            rows.current?.lastElementChild?.scrollIntoView({ block: 'center' });
        }
    }, [written, rows]);

    return countWritten;
}
