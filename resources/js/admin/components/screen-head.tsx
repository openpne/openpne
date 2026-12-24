import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';

/** App\Admin\Screen::head() */
export interface ScreenProps {
    title: string;
    url: string;
    note: string | null;
    links: ScreenRow[];
}

/** The title of a screen, the screens it leads to, and as children what it does itself. */
export function ScreenHead({ title, note, links, children }: Pick<ScreenProps, 'title' | 'note' | 'links'> & { children?: ReactNode }) {
    return (
        <div className="space-y-2">
            <Head title={title} />
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Heading>{title}</Heading>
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
