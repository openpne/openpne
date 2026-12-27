import type { ResolvedComponent } from '@inertiajs/react';

/**
 * The glob decides the production bundle's contents, so excluding `*.test.tsx` is load-bearing: a
 * matched test file becomes a lazy chunk carrying @testing-library and vitest into public/build.
 * Both patterns have to keep the same `../pages` base, because the negation is resolved against the
 * base the affirmative one establishes.
 */
// eslint-disable-next-line no-restricted-syntax -- the one glob over modules; every other is refused (tests/js/eslint.config.js)
export const pageModules = import.meta.glob<ResolvedComponent>(['../pages/**/*.tsx', '!../pages/**/*.test.tsx']);

/** Keys are relative to this module, not to the caller, so no caller builds one itself. */
export const pagePath = (name: string) => `../pages/${name}.tsx`;

let failedAhead = false;

/**
 * Loads a page's module before the page is asked for. False when some file of it could not be fetched, which Chrome
 * before 158 or so remembers for as long as the document lives: every page that needs the file fails at once from then
 * on, so `aFetchAheadFailed` tells the resolver to load such a page as a document instead.
 */
export async function fetchAhead(name: string): Promise<boolean> {
    try {
        await pageModules[pagePath(name)]?.();

        return true;
    } catch {
        failedAhead = true;

        return false;
    }
}

export const aFetchAheadFailed = () => failedAhead;
