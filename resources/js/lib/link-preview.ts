import type { Page } from '@inertiajs/core';
import type { router as inertiaRouter } from '@inertiajs/react';

/** Keeps the shell's og:title on the page shown (docs/internals/modern-frame.md, "A link pasted elsewhere"). */
export function installLinkPreview(router: Pick<typeof inertiaRouter, 'on'>): void {
    const follow = (event: { detail: { page?: Page } }) => {
        const tag = document.querySelector<HTMLMetaElement>('meta[data-site-title]');
        const title = event.detail.page?.props.linkTitle;
        if (tag) {
            tag.content = typeof title === 'string' ? title : (tag.dataset.siteTitle ?? '');
        }
    };

    router.on('navigate', follow);
    // The page shown can be replaced in place, by a reload or a refused form, and then no navigate fires.
    router.on('success', follow);
    router.on('error', follow);
}
