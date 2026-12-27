import { Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { ListRow, stretchedLink } from '@/components/ui/surface';
import { cn } from '@/lib/utils';

/**
 * A row of a {@link HomeSection}. What leads it, a face or a day, is what tells one row from the next.
 * Title-first rather than the canonical EntryRow: inside a section about one group or one member the
 * question is what there is, not who posted it.
 */
export function SectionRow({ href, lead, title, titleClassName, meta, counts }: { href: string; lead: ReactNode; title: ReactNode; titleClassName?: string; meta?: ReactNode; counts?: ReactNode }) {
    return (
        <ListRow rowLink className="min-h-16">
            {lead}
            <div className="min-w-0 flex-1">
                <Link href={href} className={cn(stretchedLink, 'text-base text-foreground')}>
                    <span className={cn('line-clamp-2 wrap-anywhere', titleClassName)}>{title}</span>
                </Link>
                {/* The counts stand here rather than beside the title, which a narrow phone would leave no room. */}
                <div className="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs text-muted-foreground empty:hidden">
                    {meta}
                    {counts && <span className="ml-auto flex shrink-0 items-center gap-2 empty:hidden">{counts}</span>}
                </div>
            </div>
        </ListRow>
    );
}

/** The last row of a section that the viewer may add to. */
export function AddRow({ href, children }: { href: string; children: string }) {
    return (
        <ListRow rowLink className="min-h-12">
            <span className="flex w-10 shrink-0 justify-center text-link">
                <Plus className="size-5" aria-hidden />
            </span>
            <Link href={href} className={cn(stretchedLink, 'text-sm text-link')}>
                {children}
            </Link>
        </ListRow>
    );
}
