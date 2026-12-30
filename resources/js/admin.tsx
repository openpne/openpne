import { createInertiaApp, http, router } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { AdminLayout, type AdminPageProps } from '@/admin/admin-layout';
import { installIconRaster } from '@/admin/draw-icon-raster';
import BannerImageFormPage from '@/admin/pages/banner-image-form';
import BannerSettingsPage from '@/admin/pages/banner-settings';
import BaseSettingsPage from '@/admin/pages/base-settings';
import CacheToolsPage from '@/admin/pages/cache-tools';
import DashboardPage from '@/admin/pages/dashboard';
import DesignSettingsPage from '@/admin/pages/design-settings';
import FilesPage from '@/admin/pages/files';
import GadgetFormPage from '@/admin/pages/gadget-form';
import GroupCategoryFormPage from '@/admin/pages/group-category-form';
import GroupFormPage from '@/admin/pages/group-form';
import GroupsPage from '@/admin/pages/groups';
import InviteMembersPage from '@/admin/pages/invite-members';
import ItemsPage from '@/admin/pages/items';
import LookPage from '@/admin/pages/look';
import MailTemplateFormPage from '@/admin/pages/mail-template-form';
import MailTemplatesPage from '@/admin/pages/mail-templates';
import MemberFieldsPage from '@/admin/pages/member-fields';
import MembersPage from '@/admin/pages/members';
import NavigationFormPage from '@/admin/pages/navigation-form';
import OperationsPage from '@/admin/pages/operations';
import PostsPage from '@/admin/pages/posts';
import ProfileFormPage from '@/admin/pages/profile-form';
import ProposalsPage from '@/admin/pages/proposals';
import ReactionFormPage from '@/admin/pages/reaction-form';
import SettingsIndexPage from '@/admin/pages/settings-index';
import SettingsPage from '@/admin/pages/settings';
import SiteReportPage from '@/admin/pages/site-report';
import StickerFormPage from '@/admin/pages/sticker-form';
import ThemeSettingsPage from '@/admin/pages/theme-settings';
import { HttpErrorDialog } from '@/components/http-error-dialog';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/color-mode';
import { currentXsrfCookieName } from '@/lib/csrf';
import { installDocumentLocale } from '@/lib/document-locale';
import { installFocusFirstError } from '@/lib/focus-first-error';
import { installHttpExceptionHandling } from '@/lib/http-exception';
import { installKeepFocus } from '@/lib/keep-focus';
import { installPageMember } from '@/lib/page-member';
import { installSubmitKey } from '@/lib/submit-key';
import { installRetryImages } from '@/lib/retry-images';
import { installRevalidateOnRestore } from '@/lib/revalidate-on-restore';
import { installUnsavedGuard } from '@/lib/unsaved-guard';
import { installViewportPan } from '@/lib/viewport-pan';

const pages = {
    'base-settings': BaseSettingsPage,
    look: LookPage,
    'design-settings': DesignSettingsPage,
    'theme-settings': ThemeSettingsPage,
    'banner-settings': BannerSettingsPage,
    'cache-tools': CacheToolsPage,
    'mail-templates': MailTemplatesPage,
    'mail-template-form': MailTemplateFormPage,
    dashboard: DashboardPage,
    files: FilesPage,
    groups: GroupsPage,
    'group-form': GroupFormPage,
    'invite-members': InviteMembersPage,
    operations: OperationsPage,
    members: MembersPage,
    'member-fields': MemberFieldsPage,
    posts: PostsPage,
    proposals: ProposalsPage,
    settings: SettingsPage,
    'settings-index': SettingsIndexPage,
    'site-report': SiteReportPage,
    items: ItemsPage,
    'navigation-form': NavigationFormPage,
    'gadget-form': GadgetFormPage,
    'banner-image-form': BannerImageFormPage,
    'group-category-form': GroupCategoryFormPage,
    'profile-form': ProfileFormPage,
    'reaction-form': ReactionFormPage,
    'sticker-form': StickerFormPage,
};

installUnsavedGuard(router);

void createInertiaApp({
    title: (title, page) => [title, (page.props as unknown as AdminPageProps).panelName].filter(Boolean).join(' - '),
    http: { xsrfCookieName: currentXsrfCookieName() },
    defaults: {
        // What tells these visits from the member app's (App\Http\Middleware\LoadAdminRealmInFull).
        visitOptions: (_href: string, options: { headers?: Record<string, string> }) => ({ headers: { ...options.headers, 'X-Admin-App': '1' } }),
    },
    resolve: (name) => pages[name as keyof typeof pages],
    // The look editor fills the window with its preview.
    layout: (name: string) => (name === 'look' ? undefined : AdminLayout),
    setup({ el, App, props }) {
        installPageMember(router, http, props.initialPage);
        installHttpExceptionHandling();
        installKeepFocus();
        installRetryImages();
        installSubmitKey();
        installViewportPan();
        installRevalidateOnRestore(router);
        installDocumentLocale(router);
        installFocusFirstError(router);
        installIconRaster(router, props.initialPage.props);
        createRoot(el).render(
            <TooltipProvider delayDuration={500} skipDelayDuration={300} disableHoverableContent>
                <App {...props} />
                <HttpErrorDialog />
            </TooltipProvider>,
        );
    },
    progress: { color: '#b45309' },
});
