import { createInertiaApp, http, type ResolvedComponent, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { FileHandOver } from '@/components/file-hand-over';
import { HttpErrorDialog } from '@/components/http-error-dialog';
import { MemberLayout } from '@/components/member-layout';
import { PageAnnouncer } from '@/components/page-announcer';
import { TooltipProvider } from '@/components/ui/tooltip';
// Imported here, not from the settings page's `useColorMode`, so the color-mode listener installs
// on every Modern page.
import '@/lib/color-mode';
import { installBackNav } from '@/lib/back-nav';
import { currentXsrfCookieName } from '@/lib/csrf';
import { installDocumentLocale } from '@/lib/document-locale';
import { installByPointer } from '@/lib/by-pointer';
import { installDragSelect } from '@/lib/drag-select';
import { conversationVisitOptions } from '@/lib/chat/opening-scroll';
import { installFileHandOver } from '@/lib/file-hand-over';
import { installFocusFirstError } from '@/lib/focus-first-error';
import { installHistoryRestore } from '@/lib/history-restore';
import { installHttpExceptionHandling } from '@/lib/http-exception';
import { installKeepFocus } from '@/lib/keep-focus';
import { installKeptWriting } from '@/lib/kept-writing';
import { installLinkPreview } from '@/lib/link-preview';
import { installNotificationOpen } from '@/lib/notification-open';
import { installReturnLanding, trackPageLanding } from '@/lib/page-landing';
import { installPageMember } from '@/lib/page-member';
import { aFetchAheadFailed, pageModules, pagePath } from '@/lib/page-modules';
import { preloadPlaces } from '@/lib/preload-places';
import { installPlaceReturn } from '@/lib/page-box';
import { installPutKeyboardAway } from '@/lib/put-keyboard-away';
import { installSubmitKey } from '@/lib/submit-key';
import { installSendKey } from '@/lib/send-key';
import { installReferrerPolicy } from '@/lib/referrer-policy';
import { installRefreshOnReturn } from '@/lib/refresh-on-return';
import { installRetryImages } from '@/lib/retry-images';
import { installRevalidateOnRestore } from '@/lib/revalidate-on-restore';
import { withUnreadPrefix } from '@/lib/unread-title';
import { installTapPutsAway } from '@/lib/tap-puts-away';
import { holdsUnsavedWriting, installUnsavedGuard } from '@/lib/unsaved-guard';
import { installViewportPan } from '@/lib/viewport-pan';
import { installVisitMark } from '@/lib/visit-mark';
import type { PageProps } from '@/types';

// Keep this entry free of React component definitions: a component makes it a Vite Fast Refresh
// boundary, and plugin-react's boundary self-import re-runs the top-level createRoot in dev,
// mounting the app twice.

// The site name is site-invariant, so capturing the initial page's value is enough; VITE_APP_NAME
// is only the pre-mount fallback.
let appName = (import.meta.env.VITE_APP_NAME as string | undefined) ?? 'OpenPNE';

// Installed from the module top level, before DOMContentLoaded: a listener added any later misses
// a notification tap.
const notificationOpen = installNotificationOpen((url) => router.visit(url));
const offFirstNavigate = router.on('navigate', () => {
    offFirstNavigate();
    notificationOpen.ready();
});

// Before Inertia starts, so a popstate reaches the guard's listener ahead of the router's.
installUnsavedGuard(router);
// Before the first page mounts, which reads what is kept.
installKeptWriting(router);

void createInertiaApp({
    // The head manager owns the title write (docs/internals/notifications.md, "Liveness"); auth
    // pages share no `unread`, so no prefix survives a SPA logout.
    title: (title, page) =>
        withUnreadPrefix(title ? `${title} - ${appName}` : appName, (page.props as PageProps).unread?.notifications ?? 0),
    http: { xsrfCookieName: currentXsrfCookieName() },
    defaults: {
        // Inertia asks this for every visit, and it is the one place a destination can decline
        // being scrolled.
        visitOptions: (_href: string, options: { preserveScroll?: unknown }) => conversationVisitOptions(options),
    },
    resolve: (name, page) =>
        trackPageLanding(
            resolvePageComponent<ResolvedComponent>(pagePath(name), pageModules).catch((error: unknown) => {
                if (page === undefined || !aFetchAheadFailed()) {
                    throw error;
                }
                window.location.assign(page.url);

                // Nothing to show before the document that replaces this one.
                return new Promise<ResolvedComponent>(() => {});
            }),
        ),
    // A page overrides its frame by returning an object from `Page.layout` (Inertia merges it into
    // this layout's props); returning a component instead replaces the layout entirely.
    layout: (name: string) => (name.startsWith('auth/') ? undefined : MemberLayout),
    setup({ el, App, props }) {
        // Read by now. Left in, it would outlast a logout, which does not load a new document.
        document.querySelector('script[data-page]')?.remove();
        appName = (props.initialPage.props as PageProps).name || appName;
        // Before the app mounts, so the first `navigate` (the initial load) is counted as the
        // session's floor rather than as a step the detail bar could offer to go back from.
        installBackNav(router);
        installReturnLanding(router);
        installPageMember(router, http, props.initialPage);
        installSendKey(router);
        installHttpExceptionHandling();
        installFileHandOver();
        installByPointer();
        installDragSelect();
        installKeepFocus();
        installPutKeyboardAway();
        installPlaceReturn(router);
        installSubmitKey();
        installTapPutsAway();
        installFocusFirstError(router);
        installRetryImages();
        installViewportPan();
        installVisitMark(router);
        // Before the app mounts likewise: a page that revalidates on a restore has to find the
        // record already there when it arrives.
        installHistoryRestore();
        installRevalidateOnRestore(router);
        installRefreshOnReturn(router, holdsUnsavedWriting);
        installLinkPreview(router);
        if (document.documentElement.hasAttribute('data-look-preview')) {
            // The login form takes the focus as it opens, which here would take it from the field being written in.
            HTMLElement.prototype.focus = () => {};
            // Before the router starts, which would add the page's own address as a step for the editor's Back.
            window.history.replaceState(window.history.state, '', props.initialPage.url);
            void import('@/lib/look-preview').then(({ installLookPreview }) => installLookPreview());
        }
        installDocumentLocale(router);
        installReferrerPolicy(router);
        preloadPlaces(router);
        createRoot(el).render(
            // One provider for the whole app: `skipDelayDuration` is shared state, so
            // per-tooltip providers would each start their own delay again.
            // disableHoverableContent: a hoverable panel floats over the neighbouring icon and
            // eats the pointer that would have raised that icon's own label.
            <TooltipProvider delayDuration={500} skipDelayDuration={300} disableHoverableContent>
                <App {...props} />
                <FileHandOver />
                <HttpErrorDialog />
                <PageAnnouncer />
            </TooltipProvider>,
        );
    },
    // installVisitMark draws it.
    progress: false,
});
