import { Link } from '@inertiajs/react';
import type { ComponentPropsWithRef } from 'react';

/** App\Admin\AdminApp::link(): `inApp` is a screen of this app; any other is a Filament page, which only a full load can open. */
export interface ScreenRow {
    label: string;
    url: string;
    inApp: boolean;
}

export function ScreenLink({ screen, ...props }: { screen: ScreenRow } & Omit<ComponentPropsWithRef<'a'>, 'href' | 'onProgress'>) {
    return screen.inApp ? <Link href={screen.url} {...(props as object)} /> : <a href={screen.url} {...props} />;
}
