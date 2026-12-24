import type { router as inertiaRouter } from '@inertiajs/react';
import type { PageProps } from '@/types';

/** Keeps `<html lang>` on the page's locale, which a login or a logout changes without a full page load. */
export function installDocumentLocale(router: Pick<typeof inertiaRouter, 'on'>): void {
    router.on('navigate', (event) => {
        const { locale } = event.detail.page.props as unknown as Partial<PageProps>;
        if (locale) {
            document.documentElement.lang = locale.replace('_', '-');
        }
    });
}
