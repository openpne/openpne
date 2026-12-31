import { type ReactNode, useDeferredValue, useRef } from 'react';
import { useT } from '@/lib/i18n';
import { useOneTabStop } from '@/lib/use-one-tab-stop';
import { cn } from '@/lib/utils';

/**
 * The revealing states beat `pointer-fine:pointer-events-none` by selector specificity, so a bare
 * `pointer-events-auto` would tie it and leave the controls dead to every click
 * (docs/internals/reactions.md, "The row").
 * It stands over the row's first line, so it steps aside for what stands there, a link or a
 * `data-under-bar` control, while that has the focus (WCAG 2.2 2.4.11)
 * and no pointer is on the row; the next Tab into the bar brings it.
 * Focus given back by script after a press reveals nothing either (`installByPointer`).
 * Visibility, not opacity, steps aside for a mouse sweeping a selection (`installDragSelect`), since no revealing state sets it.
 */
export const REVEAL_BAR =
    'absolute right-2 -top-1 z-10 select-none [:root[data-drag-selecting]_&]:invisible flex items-center gap-1 rounded-lg border border-border bg-card px-1 py-0.5 text-sm text-muted-foreground shadow-sm opacity-0 transition-opacity motion-reduce:transition-none pointer-fine:pointer-events-none group-hover:opacity-100 group-hover:pointer-events-auto group-has-[:focus-visible]:opacity-100 group-has-[:focus-visible]:pointer-events-auto has-[[aria-expanded=true]]:opacity-100 has-[[aria-expanded=true]]:pointer-events-auto group-[:not(:hover):has(:is(a,[data-under-bar]):focus-visible)]:pointer-events-none! group-[:not(:hover):has(:is(a,[data-under-bar]):focus-visible)]:opacity-0! pointer-fine:[:root[data-by-pointer]_.group:not(:hover)_&:not(:has([aria-expanded=true]))]:opacity-0! pointer-fine:[:root[data-by-pointer]_.group:not(:hover)_&:not(:has([aria-expanded=true]))]:pointer-events-none! pointer-coarse:sr-only pointer-coarse:focus-within:not-sr-only pointer-coarse:focus-within:absolute';

/** The classes a row carries to host the bar: the bar's anchor, and a lift above its neighbours while its controls are out. */
export const REVEAL_ROW = 'group relative hover:z-10 has-[:focus-visible]:z-10 has-[[aria-expanded=true]]:z-10';

/** Set on the pressed row while its sheet is open; PRESS_ROW's tint is written against this name, which Tailwind cannot read through a variable. */
export const SHEET_TARGET = 'data-sheet-target';

/** What a press must not start (the lens and the image menu a held finger raises would land on the sheet). */
export const PRESS_ROW = 'pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none] data-sheet-target:bg-tint/12';

/**
 * The caller decides whether there is a bar at all: an empty frame over a row with no power over itself is the caller's mistake to avoid.
 * It comes right after the row is on the screen: it is most of what a conversation draws, and nothing of it shows until asked for.
 * One stop of the Tab key, or a list would take as many presses as it has rows times controls.
 */
export function RevealBar({ children, className }: { children: ReactNode; className?: string }) {
    const rowIsDrawn = useDeferredValue(true, false);
    if (!rowIsDrawn) {
        return null;
    }

    return <Controls className={className}>{children}</Controls>;
}

function Controls({ children, className }: { children: ReactNode; className?: string }) {
    const t = useT();
    const bar = useRef<HTMLDivElement>(null);
    useOneTabStop(bar);

    return (
        <div ref={bar} role="toolbar" aria-label={t('Operations')} className={cn(REVEAL_BAR, className)}>
            {children}
        </div>
    );
}
