import type { router as inertiaRouter } from '@inertiajs/react';

/**
 * The login and registration screens are answered with `Referrer-Policy: no-referrer`, and a client-side visit leaves
 * that in force on every page after them, until a full load. A refused form then has no Referer to return by, only
 * the last page the session recorded, which a page fetched on a press is not (docs/internals/sessions.md, "The previous URL").
 * So a page past those screens gets the policy SecurityHeaders gives it.
 */
export function installReferrerPolicy(router: Pick<typeof inertiaRouter, 'on'>): void {
    let meta: HTMLMetaElement | null = null;
    router.on('navigate', (event) => {
        const authScreen = event.detail.page.component.startsWith('auth/');
        if (meta === null) {
            // The document's own header holds until the member has left its first screens.
            if (authScreen) {
                return;
            }
            meta = document.createElement('meta');
            meta.name = 'referrer';
        }
        meta.content = authScreen ? 'no-referrer' : 'strict-origin-when-cross-origin';
        document.head.append(meta);
    });
}
