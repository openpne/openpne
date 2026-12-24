import { usePage } from '@inertiajs/react';
import { Globe, LogOut, Menu } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { FlashMessage } from '@/components/flash-message';
import { SkipLink } from '@/components/skip-link';
import { Button } from '@/components/ui/button';
import { Dialog, DialogTitle, DialogTrigger, SheetContent } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** A row of the panel's sidebar; one without an address only heads its children. */
interface NavigationRow extends Omit<ScreenRow, 'url'> {
    url: string | null;
    newTab: boolean;
    badge: string | null;
    children: NavigationRow[];
}

interface NavigationGroup {
    label: string | null;
    items: NavigationRow[];
}

export type AdminPageProps = PageProps & { panelName: string; navigation: NavigationGroup[] };

const lines = (message: string) => <span className="break-words whitespace-pre-line">{message}</span>;

export function AdminLayout({ children }: { children?: ReactNode }) {
    const t = useT();
    const { panelName: title, flash } = usePage<AdminPageProps>().props;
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
                    <SheetContent closeLabel={t('Close')} aria-describedby={undefined} className="overflow-y-auto">
                        <DialogTitle asChild>
                            <Heading as="h2" variant="section" className="mr-10 mb-3">
                                {title}
                            </Heading>
                        </DialogTitle>
                        <Navigation onNavigate={() => setOpen(false)} />
                    </SheetContent>
                </Dialog>
                <p className="min-w-0 flex-1 truncate">{title}</p>
                <LanguageSwitch />
                <form method="post" action="/admin/logout">
                    <input type="hidden" name="_token" value={csrfToken()} />
                    <Button type="submit" variant="ghost" size="sm" aria-label={t('Log out')}>
                        <LogOut className="size-4" aria-hidden />
                        <span className="max-sm:hidden">{t('Log out')}</span>
                    </Button>
                </form>
            </header>
            <div className="lg:flex">
                <aside className="sticky top-14 h-[calc(100dvh-3.5rem)] w-64 shrink-0 overflow-y-auto border-r border-border p-3 max-lg:hidden">
                    <Navigation />
                </aside>
                <main id="main" className="min-w-0 flex-1 space-y-4 px-3 py-5 pb-safe-4 outline-none sm:px-6 lg:px-8">
                    {flash.status && <FlashMessage>{lines(flash.status)}</FlashMessage>}
                    {flash.error && <FlashMessage variant="error">{lines(flash.error)}</FlashMessage>}
                    {children}
                </main>
            </div>
            <ConfirmDialogHost />
        </div>
    );
}

function Navigation({ onNavigate }: { onNavigate?: () => void }) {
    const t = useT();
    const { props, url } = usePage<AdminPageProps>();
    const here = url.replace(/\?.*/, '');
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

const pathOf = (row: NavigationRow): string | null => (row.url === null ? null : new URL(row.url, window.location.origin).pathname);

/** On the row's page, or on one under it: a form opened from its list. The dashboard's address stands before every other. */
const isCurrent = (row: NavigationRow, here: string): boolean => {
    const path = pathOf(row);

    return path !== null && (path === here || (path !== '/admin' && here.startsWith(`${path}/`)));
};

/** As in Filament's sidebar, a row's children show while it or one of them is the page, or while nothing else would lead to them. */
const isOpen = (row: NavigationRow, here: string): boolean =>
    row.url === null || isCurrent(row, here) || row.children.some((child) => isCurrent(child, here));

function Rows({ rows, here, onNavigate }: { rows: NavigationRow[]; here: string; onNavigate?: () => void }) {
    const t = useT();

    return (
        <ul>
            {rows.map((row, index) => {
                const current = isCurrent(row, here);
                const content = (
                    <>
                        <span className="min-w-0 flex-1">{row.label}</span>
                        {row.badge && <span className="rounded-full bg-muted px-2 text-xs text-muted-foreground">{row.badge}</span>}
                        {row.newTab && <span className="sr-only" data-new-tab-notice={t('Opens in a new tab')} />}
                    </>
                );

                return (
                    <li key={row.url ?? index}>
                        {row.url === null ? (
                            <p className="flex min-h-10 items-center gap-2 px-3">{content}</p>
                        ) : (
                            <ScreenLink
                                screen={{ ...row, url: row.url }}
                                className={cn(
                                    'flex min-h-10 items-center gap-2 rounded-field px-3 transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring',
                                    current && 'bg-muted text-primary',
                                )}
                                aria-current={current ? (pathOf(row) === here ? 'page' : 'true') : undefined}
                                onClick={onNavigate}
                                {...(row.newTab && { target: '_blank', rel: 'noopener' })}
                            >
                                {content}
                            </ScreenLink>
                        )}
                        {row.children.length > 0 && isOpen(row, here) && (
                            <div className="pl-4">
                                <Rows rows={row.children} here={here} onNavigate={onNavigate} />
                            </div>
                        )}
                    </li>
                );
            })}
        </ul>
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
        <Button variant="ghost" size="sm" onClick={() => void change()} title={t('Switch to :language', { language })}>
            <Globe className="size-4" aria-hidden />
            {language}
        </Button>
    );
}

/** For a form the browser itself sends; the visits carry the cookie's. */
export function csrfToken(): string {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}
