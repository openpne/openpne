import { Link } from '@inertiajs/react';
import type { ComponentPropsWithRef } from 'react';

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
