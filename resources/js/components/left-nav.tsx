import { Link, usePage } from '@inertiajs/react';
import { LogIn, Pencil } from 'lucide-react';
import { AvatarMenu } from '@/components/avatar-menu';
import { BrandLockup } from '@/components/brand-lockup';
import { LayoutHook } from '@/components/layout-hook';
import { AdminPanelRow, NavItems } from '@/components/nav-items';
import { ActionLink } from '@/components/ui/action-link';
import { useT } from '@/lib/i18n';
import { pressPrefetch } from '@/lib/press-prefetch';
import type { PageProps } from '@/types';

export function LeftNav() {
    const t = useT();
    const { auth, enabledFeatures, talkNavRooms } = usePage<PageProps>().props;

    return (
        // Full-height at lg+, so on a tablet running the installed app its first and last rows would
        // sit under the status bar / home indicator without the insets. No higher than the box of a conversation,
        // which a tablet's keyboard makes shorter: that would end below its composer.
        <aside data-in-box className="sticky top-screen hidden h-[var(--seen-height,100dvh)] w-64 shrink-0 flex-col gap-2 border-r border-border px-2 py-4 pt-safe-4 pb-safe-4 lg:flex">
            <Link
                href="/"
                data-look="logo"
                {...pressPrefetch('/')}
                className="flex min-h-11 items-center gap-3 rounded-full px-2 transition hover:bg-accent"
            >
                <BrandLockup size="md" nameClassName="truncate" />
            </Link>
            {auth.user ? (
                <>
                    {/* Relative, or the words in it for a screen reader alone would stand below its foot, and make a page around it longer. */}
                    <nav className="relative flex-1 overflow-y-auto">
                        <NavItems rooms={talkNavRooms} />
                    </nav>
                    {/* The desktop counterpart of the dashboard's action FAB — it follows the same unit. */}
                    {enabledFeatures.diary && (
                        <ActionLink href="/diary/new" shape="pill">
                            <Pencil className="size-5" strokeWidth={2.25} />
                            {t('Post %diary%')}
                        </ActionLink>
                    )}
                    {/* Outside the scrolling list, so a long room list cannot push it below the fold. */}
                    <div className="border-t border-border pt-2">
                        {auth.user.canAccessAdmin && <AdminPanelRow />}
                        <AvatarMenu user={auth.user} />
                    </div>
                </>
            ) : (
                <nav className="flex-1">
                    <Link
                        href="/login"
                        className="flex min-h-11 items-center gap-3 rounded-full px-3 text-base text-foreground transition hover:bg-accent"
                    >
                        <LogIn className="size-5 shrink-0" />
                        <span>{t('Log In')}</span>
                    </Link>
                </nav>
            )}
            <LayoutHook name="modern.left_nav_end" />
        </aside>
    );
}
