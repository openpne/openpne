import { Link } from '@inertiajs/react';
import type { ComponentPropsWithRef } from 'react';
import { useT } from '@/lib/i18n';

/** App\Admin\AdminApp::link(): `inApp` is a screen of this app; any other is a page of the site or of a package, which only a full load can open. */
export interface ScreenRow {
    label: string;
    url: string;
    inApp: boolean;
    /** How many things wait there; left out for none. */
    badge?: number;
    /** On a page that this row stands for though its address is another's: a screen of settings. */
    current?: true;
}

export function ScreenLink({ screen, ...props }: { screen: ScreenRow } & Omit<ComponentPropsWithRef<'a'>, 'href' | 'onProgress'>) {
    return screen.inApp ? <Link href={screen.url} {...(props as object)} /> : <a href={screen.url} {...props} />;
}

/** How many things wait behind a row, where any do. */
export function RowBadge({ screen }: { screen: ScreenRow }) {
    const t = useT();
    if (screen.badge === undefined) {
        return null;
    }

    return (
        <span className="ml-2 shrink-0 rounded-full bg-primary/15 px-2 text-xs text-foreground">
            {screen.badge}
            <span className="sr-only"> {t('waiting')}</span>
        </span>
    );
}
