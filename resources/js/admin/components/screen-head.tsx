import { Head, Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';

/** App\Admin\Screen::head() */
export interface ScreenProps {
    title: string;
    url: string;
    /** The list this screen is one of: that of the settings. */
    back?: ScreenRow | null;
    note: string | null;
    links: ScreenRow[];
}

export function BackLink({ screen }: { screen: Pick<ScreenRow, 'label' | 'url'> }) {
    return (
        <Link
            href={screen.url}
            className="-ml-1 flex min-h-10 w-fit items-center gap-1 text-sm text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring"
        >
            <ChevronLeft className="size-4" aria-hidden />
            {screen.label}
        </Link>
    );
}

/** The title of a screen, the screens it leads to, and as children what it does itself. */
export function ScreenHead({ title, back, note, links, children }: Pick<ScreenProps, 'title' | 'back' | 'note' | 'links'> & { children?: ReactNode }) {
    return (
        <div className="space-y-2">
            <Head title={title} />
            <div className="flex flex-wrap items-end justify-between gap-2">
                <div>
                    {back && <BackLink screen={back} />}
                    <Heading>{title}</Heading>
                </div>
                {(links.length > 0 || children) && (
                    <div className="flex flex-wrap items-center gap-2">
                        {links.map((screen) => (
                            <ScreenLink key={screen.url} screen={screen} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                                {screen.label}
                            </ScreenLink>
                        ))}
                        {children}
                    </div>
                )}
            </div>
            {note && <p className="text-sm text-muted-foreground">{note}</p>}
        </div>
    );
}
