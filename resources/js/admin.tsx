import { createInertiaApp, router } from '@inertiajs/react';
import { LaravelReactI18nProvider } from 'laravel-react-i18n';
import { createRoot } from 'react-dom/client';
import { AdminLayout, type AdminPageProps } from '@/admin/admin-layout';
import BannerImageFormPage from '@/admin/pages/banner-image-form';
import BannerSettingsPage from '@/admin/pages/banner-settings';
import BaseSettingsPage from '@/admin/pages/base-settings';
import CacheToolsPage from '@/admin/pages/cache-tools';
import DashboardPage from '@/admin/pages/dashboard';
import DesignSettingsPage from '@/admin/pages/design-settings';
import GadgetFormPage from '@/admin/pages/gadget-form';
import GroupCategoryFormPage from '@/admin/pages/group-category-form';
import InviteMembersPage from '@/admin/pages/invite-members';
import ItemsPage from '@/admin/pages/items';
import LookPage from '@/admin/pages/look';
import MailTemplateFormPage from '@/admin/pages/mail-template-form';
import MailTemplatesPage from '@/admin/pages/mail-templates';
import MembersPage from '@/admin/pages/members';
import NavigationFormPage from '@/admin/pages/navigation-form';
import PostsPage from '@/admin/pages/posts';
import ProfileFormPage from '@/admin/pages/profile-form';
import ReactionFormPage from '@/admin/pages/reaction-form';
import SettingsPage from '@/admin/pages/settings';
import StickerFormPage from '@/admin/pages/sticker-form';
import ThemeSettingsPage from '@/admin/pages/theme-settings';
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
    'design-settings': DesignSettingsPage,
    'theme-settings': ThemeSettingsPage,
    'banner-settings': BannerSettingsPage,
    'cache-tools': CacheToolsPage,
    'mail-templates': MailTemplatesPage,
    'mail-template-form': MailTemplateFormPage,
    dashboard: DashboardPage,
    'invite-members': InviteMembersPage,
    members: MembersPage,
    posts: PostsPage,
    settings: SettingsPage,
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
