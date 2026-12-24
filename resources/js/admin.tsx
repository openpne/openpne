import { createInertiaApp, router } from '@inertiajs/react';
import { LaravelReactI18nProvider } from 'laravel-react-i18n';
import { createRoot } from 'react-dom/client';
import { AdminLayout } from '@/admin/admin-layout';
import BaseSettingsPage from '@/admin/pages/base-settings';
import GadgetFormPage from '@/admin/pages/gadget-form';
import ItemsPage from '@/admin/pages/items';
import LookPage from '@/admin/pages/look';
import MembersPage from '@/admin/pages/members';
import NavigationFormPage from '@/admin/pages/navigation-form';
import SettingsPage from '@/admin/pages/settings';
import { HttpErrorDialog } from '@/components/http-error-dialog';
import { SyncLocaleWithServer } from '@/components/sync-locale';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/color-mode';
import { currentXsrfCookieName } from '@/lib/csrf';
import { installHttpExceptionHandling } from '@/lib/http-exception';
import { installRevalidateOnRestore } from '@/lib/revalidate-on-restore';
import { installUnsavedGuard } from '@/lib/unsaved-guard';
import type { PageProps } from '@/types';

const pages = {
    'base-settings': BaseSettingsPage,
    look: LookPage,
    members: MembersPage,
    settings: SettingsPage,
    items: ItemsPage,
    'navigation-form': NavigationFormPage,
    'gadget-form': GadgetFormPage,
};

installUnsavedGuard(router);

void createInertiaApp({
    title: (title, page) => [title, (page.props as PageProps).name].filter(Boolean).join(' - '),
    http: { xsrfCookieName: currentXsrfCookieName() },
    defaults: {
        // What tells these visits from the member app's (App\Http\Middleware\LoadAdminRealmInFull).
        visitOptions: (_href: string, options: { headers?: Record<string, string> }) => ({ headers: { ...options.headers, 'X-Admin-App': '1' } }),
    },
    resolve: (name) => pages[name as keyof typeof pages],
    // The look editor fills the window with its preview.
    layout: (name: string) => (name === 'look' ? undefined : AdminLayout),
    setup({ el, App, props }) {
        installHttpExceptionHandling();
        installRevalidateOnRestore(router);
        createRoot(el).render(
            <LaravelReactI18nProvider
                locale={(props.initialPage.props as PageProps).locale}
                fallbackLocale="en"
                files={import.meta.glob('/lang/*.json', { eager: true })}
            >
                <SyncLocaleWithServer />
                <TooltipProvider delayDuration={500} skipDelayDuration={300} disableHoverableContent>
                    <App {...props} />
                    <HttpErrorDialog />
                </TooltipProvider>
            </LaravelReactI18nProvider>,
        );
    },
    progress: { color: '#b45309' },
});
