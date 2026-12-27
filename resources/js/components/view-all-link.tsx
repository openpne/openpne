import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

/** The way from a block that shows a few rows to the screen that has them all. */
export function ViewAllLink({ href, label }: { href: string; label: string }) {
    return (
        <Link href={href} className="touch-room-3 flex shrink-0 items-center gap-0.5 text-sm text-muted-foreground transition-colors hover:text-foreground">
            {label}
            <ChevronRight className="size-4" aria-hidden />
        </Link>
    );
}
