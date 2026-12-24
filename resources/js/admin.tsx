import { createInertiaApp, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { AdminLayout } from '@/admin/admin-layout';
import MembersPage from '@/admin/pages/members';
import PostsPage from '@/admin/pages/posts';
import SettingsPage from '@/admin/pages/settings';
import { HttpErrorDialog } from '@/components/http-error-dialog';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/color-mode';
import { currentXsrfCookieName } from '@/lib/csrf';
import { installDocumentLocale } from '@/lib/document-locale';
import { installHttpExceptionHandling } from '@/lib/http-exception';
import { installRevalidateOnRestore } from '@/lib/revalidate-on-restore';
import { installUnsavedGuard } from '@/lib/unsaved-guard';
import type { PageProps } from '@/types';

const pages = { members: MembersPage, posts: PostsPage, settings: SettingsPage };

installUnsavedGuard(router);

void createInertiaApp({
    title: (title, page) => [title, (page.props as PageProps).name].filter(Boolean).join(' - '),
    http: { xsrfCookieName: currentXsrfCookieName() },
    defaults: {
        // What tells these visits from the member app's (App\Http\Middleware\LoadAdminRealmInFull).
        visitOptions: (_href: string, options: { headers?: Record<string, string> }) => ({ headers: { ...options.headers, 'X-Admin-App': '1' } }),
    },
    resolve: (name) => pages[name as keyof typeof pages],
    layout: () => AdminLayout,
    setup({ el, App, props }) {
        installHttpExceptionHandling();
        installRevalidateOnRestore(router);
        installDocumentLocale(router);
        createRoot(el).render(
            <TooltipProvider delayDuration={500} skipDelayDuration={300} disableHoverableContent>
                <App {...props} />
                <HttpErrorDialog />
            </TooltipProvider>,
        );
    },
    progress: { color: '#b45309' },
});
