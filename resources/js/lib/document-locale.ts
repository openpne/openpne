import type { router as inertiaRouter } from '@inertiajs/react';
import type { PageProps } from '@/types';

/**
 * Keeps `<html lang>` on the page's locale, which changes without a full page load: at a login or a logout, or when a
 * page from before a change of language is opened again. `navigate` is not enough, as a page that Back brings
 * is then refreshed in place, which fires `success` alone.
 */
export function installDocumentLocale(router: Pick<typeof inertiaRouter, 'on'>): void {
    const follow = (props: unknown) => {
        const { locale } = props as Partial<PageProps>;
        const lang = locale?.replace('_', '-');
        // Written again, though the same, it has the browser work out the style of the whole page once more.
        if (lang && document.documentElement.lang !== lang) {
            document.documentElement.lang = lang;
        }
    };
    router.on('navigate', (event) => follow(event.detail.page.props));
    router.on('success', (event) => follow(event.detail.page.props));
}
