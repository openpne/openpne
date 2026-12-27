import { type CSSProperties, useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { LogOut, Menu, UserRound } from 'lucide-react';
import { useT } from '@/lib/i18n';
import { useSignOut } from '@/lib/offline/sign-out';
import { Dialog, DialogTitle, DialogTrigger, SheetContent } from '@/components/ui/dialog';
import { BrandLockup } from '@/components/brand-lockup';
import { CopyLinkButton } from '@/components/row/copy-link-item';
import { canCopyLink } from '@/components/row/row-sheet';
import { NavItems } from '@/components/nav-items';
import { badgePhrase } from '@/lib/count-phrase';
import { bottomNavSections, NOTIFICATIONS_SECTION } from '@/lib/member-chrome';
import { pressPrefetch } from '@/lib/press-prefetch';
import { isStandalone } from '@/lib/standalone';
import type { PageProps } from '@/types';

/**
 * The box is the whole tap target and paints nothing: 48 is the bar's height, so the target is as
 * large as it can be without reaching into the page below, and past the 44px floor the rest of the
 * app holds to.
 */
export const BAR_CONTROL =
    '-ml-1 inline-flex size-12 shrink-0 items-center justify-center rounded-full text-muted-foreground transition hover:bg-accent';

/**
 * The same box, stacked, at the bar's other end: the glyph over the word for it. A written "Menu"
 * is what carries the pattern to readers who have not learned the three lines.
 */
const BAR_CONTROL_LABELED =
    '-mr-1 inline-flex size-12 shrink-0 flex-col items-center justify-center gap-0.5 rounded-full text-muted-foreground transition hover:bg-accent';

/**
 * The phone's nav sheet: brand (home), the nav, and the account rows the bars carry no menu for.
 * It opens from the right, its trigger's side.
 */
export function NavDrawer() {
    const t = useT();
    const { props } = usePage<PageProps>();
    const [open, setOpen] = useState(false);

    // Where the site has no tab for the notifications, the way to them is here, and so is their dot.
    const unseen = bottomNavSections(props.enabledFeatures, props.modernHome, props.menu).some(({ id }) => id === NOTIFICATIONS_SECTION.id) ? 0 : (props.unread?.notifications ?? 0);

    // The browser's back and forward swap the page under an open drawer, which the layout keeps mounted.
    useEffect(() => (open ? router.on('navigate', () => setOpen(false)) : undefined), [open]);

    return (
        <Dialog open={open || props.menuOpen === true} onOpenChange={setOpen}>
            {/* No aria-label and no Tip: the word under the glyph is the name, and one spelled above
                it — announced or floated — would replace what the reader can see. */}
            <DialogTrigger className={BAR_CONTROL_LABELED}>
                <span className="relative inline-flex">
                    <Menu className="size-6" aria-hidden />
                    {unseen > 0 && <span aria-hidden className="absolute -top-1 -right-1 size-2 rounded-full bg-selected" />}
                </span>
                <span className="text-2xs leading-none">{t('Menu')}</span>
                {unseen > 0 && <span className="sr-only">{badgePhrase(t, NOTIFICATIONS_SECTION.badge, unseen)}</span>}
            </DialogTrigger>
            <SheetContent
                side="right"
                closeLabel={t('Close')}
                // In the preview the focus stays in the editor beside it.
                onOpenAutoFocus={(event) => props.menuOpen && event.preventDefault()}
                // The full-bleed drawer keeps the bar's top rhythm: 4px of line, then the row.
                className="pt-safe-1"
            >
                {/* The bar's line continues across the drawer: opening it swaps the page under the
                    site's colors, not the site. */}
                <span aria-hidden className="absolute inset-x-0 top-safe h-1 bg-(--site-color)" style={{ '--site-color': props.snsLogo.color } as CSSProperties} />
                <DialogTitle asChild>
                    <Link
                        href="/"
                        {...pressPrefetch('/')}
                        onClick={() => setOpen(false)}
                        // The bar's mark geometry, restated — same gutter, same row — so the mark holds
                        // still while the drawer opens and closes under it. The end padding is the close
                        // button's, which floats over the row.
                        className="mb-2 flex min-h-12 shrink-0 items-center gap-2 pr-12"
                    >
                        <BrandLockup size="sm" nameClassName="truncate" />
                    </Link>
                </DialogTitle>
                <nav className="flex-1 overflow-y-auto">
                    <NavItems onNavigate={() => setOpen(false)} withAdminPanel />
                </nav>
                <AccountRows onNavigate={() => setOpen(false)} />
            </SheetContent>
        </Dialog>
    );
}

/** The account rows at the drawer's foot: the phone bars carry no account menu, so what one would hold lives here. */
function AccountRows({ onNavigate }: { onNavigate: () => void }) {
    const t = useT();
    const signOut = useSignOut();
    const { props } = usePage<PageProps>();
    const user = props.auth.user;

    if (!user) {
        return null;
    }

    const row = 'flex min-h-11 w-full items-center gap-3 rounded-full px-3 text-base text-muted-foreground transition hover:bg-accent';

    return (
        <ul className="mt-2 flex flex-col gap-1 border-t border-border pt-2">
            {isStandalone() && canCopyLink() && (
                <li>
                    <CopyLinkButton link={() => window.location.href} label={t("Copy this page's link")} onCopied={onNavigate} className={row} />
                </li>
            )}
            <li>
                <Link href={`/member/${user.id}`} onClick={onNavigate} className={row}>
                    <UserRound className="size-5 shrink-0" strokeWidth={2} />
                    <span className="flex-1 truncate">{t('Profile')}</span>
                </Link>
            </li>
            <li>
                <button type="button" onClick={() => signOut()} className={row}>
                    <LogOut className="size-5 shrink-0" strokeWidth={2} />
                    <span className="flex-1 truncate text-left">{t('Sign out')}</span>
                </button>
            </li>
        </ul>
    );
}
