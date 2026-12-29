import { router, usePage } from '@inertiajs/react';
import { ReadOnlyNotice } from '@/components/read-only-notice';
import { Check, Globe, LogOut, Menu, Moon, Sun, SunMoon, X, type LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Finder } from '@/admin/components/finder';
import { useFoundPlace } from '@/admin/found-place';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { useScrollPadding } from '@/admin/use-scroll-padding';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { FlashMessage } from '@/components/flash-message';
import { SkipLink } from '@/components/skip-link';
import { Button } from '@/components/ui/button';
import { Dialog, DialogTitle, DialogTrigger, SheetContent } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItemIndicator,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Heading } from '@/components/ui/heading';
import { useColorMode, type ColorMode } from '@/lib/color-mode';
import { xsrfHeader } from '@/lib/csrf';
import { focusMain } from '@/lib/focus-main';
import { useT } from '@/lib/i18n';
import { forgetWriting } from '@/lib/kept-writing';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

export interface NavigationGroup {
    label: string | null;
    items: ScreenRow[];
}

export type AdminPageProps = PageProps & { panelName: string; navigation: NavigationGroup[] };

/** Whether the last visit left the page scrolled where it was: an operation on a row of a list does. */
let stayed = false;
router.on('start', ({ detail }) => {
    stayed = detail.visit.preserveScroll === true;
});

const lines = (message: string) => <span className="break-words whitespace-pre-line">{message}</span>;

export function AdminLayout({ children }: { children?: ReactNode }) {
    const t = useT();
    const {
        props: { panelName: title, flash, pageMember, navigation },
        url,
    } = usePage<AdminPageProps>();
    useFoundPlace(url);
    const [open, setOpen] = useState(false);

    return (
        <div className="min-h-dvh [--modern-bottom-offset:0px] [--modern-top-offset:calc(3.5rem+env(safe-area-inset-top))]">
            <SkipLink />
            <header className="sticky top-0 z-30 flex min-h-14 items-center gap-2 border-b border-border bg-card px-3 pt-safe lg:px-6">
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogTrigger asChild>
                        <Button variant="ghost" size="icon" aria-label={t('Menu')} className="lg:hidden">
                            <Menu className="size-5" aria-hidden />
                        </Button>
                    </DialogTrigger>
                    <SheetContent
                        closeLabel={t('Close')}
                        aria-describedby={undefined}
                        className="scroll-pt-20 overflow-y-auto"
                        // It empties the box first. The phone's own Back is an Escape too, but not one of the box.
                        onEscapeKeyDown={(event) => {
                            if (event.target instanceof HTMLInputElement && event.target.value !== '') {
                                event.preventDefault();
                            }
                        }}
                        // Not the box over the menu, which would raise the keyboard of a phone.
                        onOpenAutoFocus={(event) => {
                            event.preventDefault();
                            (event.currentTarget as HTMLElement).focus();
                        }}
                    >
                        <DialogTitle asChild>
                            <Heading as="h2" variant="section" className="mr-10 mb-3">
                                {title}
                            </Heading>
                        </DialogTitle>
                        <Finder rows={navigation} onNavigate={() => setOpen(false)}>
                            <Navigation onNavigate={() => setOpen(false)} />
                        </Finder>
                    </SheetContent>
                </Dialog>
                <p className="min-w-0 flex-1 truncate">{title}</p>
                <ColorModeSwitch />
                <LanguageSwitch />
                <form method="post" action="/admin/logout" onSubmit={forgetWriting}>
                    <input type="hidden" name="_token" value={csrfToken()} />
                    <input type="hidden" name="_page_member" value={pageMember ?? ''} />
                    <Button type="submit" variant="ghost" size="sm" aria-label={t('Log out')}>
                        <LogOut className="size-4" aria-hidden />
                        <span className="max-sm:hidden">{t('Log out')}</span>
                    </Button>
                </form>
            </header>
            <div className="lg:flex">
                <aside className="sticky top-14 h-[calc(100dvh-3.5rem)] w-64 shrink-0 scroll-pt-20 overflow-y-auto border-r border-border p-3 max-lg:hidden">
                    <Finder rows={navigation}>
                        <Navigation />
                    </Finder>
                </aside>
                <main id="main" className="group/main min-w-0 flex-1 space-y-4 px-3 py-5 pb-safe-4 outline-none sm:px-6 lg:px-8">
                    <ReadOnlyNotice />
                    <Notice flash={flash} />
                    {children}
                </main>
            </div>
            <ConfirmDialogHost />
        </div>
    );
}

/**
 * What came of the last request, at the top of the page. Where the page kept its place that top may be out of sight, so
 * the message comes along under the header until it is closed or the next visit.
 */
function Notice({ flash }: { flash: PageProps['flash'] }) {
    const t = useT();
    const [shown, setShown] = useState({ flash, pinned: stayed, closed: false });
    const visible = !shown.closed && Boolean(flash.status || flash.error);
    const ref = useScrollPadding<HTMLDivElement>('top', visible && shown.pinned);
    if (shown.flash !== flash) {
        setShown({ flash, pinned: stayed, closed: false });
    }
    const close = () => {
        setShown({ ...shown, closed: true });
        // The button goes with the message.
        focusMain();
    };
    if (!visible) {
        return null;
    }

    return (
        <div ref={ref} className={cn(shown.pinned && 'sticky top-offset-2 z-20 flex items-start gap-1 rounded-md border border-border bg-background shadow-md')}>
            <div className="min-w-0 flex-1 space-y-4">
                {flash.status && (
                    // "Saved" is not true of what was changed since. Its place stays, or the form would jump at the first key.
                    <div className={cn(flash.status === t('Saved') && 'group-has-data-[save-bar=unsaved]/main:invisible')}>
                        <FlashMessage>{lines(flash.status)}</FlashMessage>
                    </div>
                )}
                {flash.error && <FlashMessage variant="error">{lines(flash.error)}</FlashMessage>}
            </div>
            {shown.pinned && (
                <Button variant="ghost" size="icon" className="size-9" aria-label={t('Close')} onClick={close}>
                    <X className="size-4" aria-hidden />
                </Button>
            )}
        </div>
    );
}

function Navigation({ onNavigate }: { onNavigate?: () => void }) {
    const t = useT();
    const { props, url } = usePage<AdminPageProps>();
    const here = url.replace(/[?#].*/, '');
    const list = useRef<HTMLElement>(null);

    // The list is longer than most windows, and a page loaded in full starts it from its top.
    useEffect(() => {
        // Nothing returned: newer browsers answer with a promise, which React would call as a clean-up.
        void list.current?.querySelector('[aria-current]')?.scrollIntoView?.({ block: 'nearest' });
    }, []);

    return (
        <nav ref={list} aria-label={t('Menu')} className="space-y-4 text-sm">
            {props.navigation.map((group, index) => (
                <div key={group.label ?? index}>
                    {group.label && <p className="px-3 pb-1 text-xs text-muted-foreground">{group.label}</p>}
                    <Rows rows={group.items} here={here} onNavigate={onNavigate} />
                </div>
            ))}
        </nav>
    );
}

/** Null for an address of a package's row that is none, which then only leads nowhere. */
const pathOf = (row: ScreenRow): string | null => {
    try {
        return new URL(row.url, window.location.origin).pathname;
    } catch {
        return null;
    }
};

/** On the row's page, or on one under it: a form opened from its list. The dashboard's address stands before every other. */
const isCurrent = (row: ScreenRow, here: string): boolean => {
    const path = pathOf(row);

    return row.current === true || path === here || (path !== null && path !== '/admin' && here.startsWith(`${path}/`));
};

function Rows({ rows, here, onNavigate }: { rows: ScreenRow[]; here: string; onNavigate?: () => void }) {
    const t = useT();

    return (
        <ul>
            {rows.map((row) => {
                const current = isCurrent(row, here);

                return (
                    <li key={row.url}>
                        <ScreenLink
                            screen={row}
                            className={cn(
                                'flex min-h-10 items-center rounded-field px-3 transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring',
                                current && 'bg-muted text-primary',
                            )}
                            aria-current={current ? (pathOf(row) === here ? 'page' : 'true') : undefined}
                            onClick={onNavigate}
                        >
                            <span className="min-w-0 flex-1 wrap-anywhere">{row.label}</span>
                            {row.badge !== undefined && (
                                <span className="ml-2 shrink-0 rounded-full bg-primary/15 px-2 text-xs text-foreground">
                                    {row.badge}
                                    <span className="sr-only"> {t('waiting')}</span>
                                </span>
                            )}
                        </ScreenLink>
                    </li>
                );
            })}
        </ul>
    );
}

const MODES: { value: ColorMode; label: string; icon: LucideIcon }[] = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'Use system setting', icon: SunMoon },
];

/** The panel's own choice, kept by the browser apart from the member pages'. */
function ColorModeSwitch() {
    const t = useT();
    const { preference, set } = useColorMode();
    const Current = MODES.find(({ value }) => value === preference)?.icon ?? SunMoon;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" aria-label={t('Appearance')}>
                    <Current className="size-4" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuRadioGroup value={preference} onValueChange={(mode) => set(mode as ColorMode)}>
                    {MODES.map(({ value, label, icon: Icon }) => (
                        <DropdownMenuRadioItem key={value} value={value} className="items-center">
                            <Icon className="size-4" aria-hidden />
                            <span className="flex-1">{t(label)}</span>
                            <DropdownMenuItemIndicator>
                                <Check className="size-4" aria-hidden />
                            </DropdownMenuItemIndicator>
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The panel's own language, which the member pages do not share. */
function LanguageSwitch() {
    const t = useT();
    const { locale } = usePage<AdminPageProps>().props;
    const target = locale === 'ja' ? 'en' : 'ja';
    const language = target === 'ja' ? '日本語' : 'English';

    const change = async () => {
        await fetch('/admin/locale/session', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
            body: JSON.stringify({ locale: target }),
        });
        window.location.reload();
    };

    return (
        <Button
            variant="ghost"
            size="sm"
            onClick={() => void change()}
            title={t('Switch to :language', { language })}
            aria-label={t('Switch to :language', { language })}
        >
            <Globe className="size-4" aria-hidden />
            {/* A phone's header has the site's name to show. */}
            <span className="max-sm:hidden">{language}</span>
        </Button>
    );
}

/** For a form the browser itself sends; the visits carry the cookie's. */
export function csrfToken(): string {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}
