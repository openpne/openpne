import type { ReactNode } from 'react';
import { BodyLink } from '@/components/body-link';

/** A link of the site's own in the menu: a path of this site as the administrator wrote it, or an address elsewhere, which opens a new tab. */
export function SiteLink({ href, className, children }: { href: string; className?: string; children: ReactNode }) {
    let url = '';
    try {
        url = new URL(href, window.location.origin).href;
    } catch {
        // Half typed, in the look editor's preview: the name alone, with nothing to press.
    }

    return (
        <BodyLink href={url} className={className}>
            {children}
        </BodyLink>
    );
}
