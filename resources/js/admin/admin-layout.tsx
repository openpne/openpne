import { Link, usePage } from '@inertiajs/react';
import { Globe, LogOut, Menu } from 'lucide-react';
import { useState, type ReactNode } from 'react';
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

interface NavigationGroup {
    label: string | null;
    /** `moved` is a screen of this app; any other is a Filament page, which only a full load can open. */
    items: { label: string; url: string; moved: boolean }[];
}

type AdminPageProps = PageProps & { navigation: NavigationGroup[] };

export function AdminLayout({ children }: { children?: ReactNode }) {
    const t = useT();
    const { name, flash } = usePage<AdminPageProps>().props;
    const [open, setOpen] = useState(false);
    const title = `${name} ${t('Admin panel')}`;

    return (
        <div className="min-h-dvh">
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
                    {flash.status && <FlashMessage>{flash.status}</FlashMessage>}
                    {flash.error && <FlashMessage variant="error">{flash.error}</FlashMessage>}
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
    const here = url.split('?')[0];

    return (
        <nav aria-label={t('Menu')} className="space-y-4 text-sm">
            {props.navigation.map((group, index) => (
                <div key={group.label ?? index}>
                    {group.label && <p className="px-3 pb-1 text-xs text-muted-foreground">{group.label}</p>}
                    <ul>
                        {group.items.map((item) => {
                            const current = new URL(item.url, window.location.origin).pathname === here;
                            const className = cn(
                                'flex min-h-10 items-center rounded-field px-3 transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring',
                                current && 'bg-muted text-primary',
                            );

                            return (
                                <li key={item.url}>
                                    {item.moved ? (
                                        <Link href={item.url} className={className} aria-current={current ? 'page' : undefined} onClick={onNavigate}>
                                            {item.label}
                                        </Link>
                                    ) : (
                                        <a href={item.url} className={className}>
                                            {item.label}
                                        </a>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ))}
        </nav>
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
