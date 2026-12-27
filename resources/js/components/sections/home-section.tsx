import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Card } from '@/components/card';
import { Heading } from '@/components/ui/heading';
import { ViewAllLink } from '@/components/view-all-link';

/**
 * A block of a member's or a group's page. Its heading stands outside the card, so the card holds one
 * kind of thing and needs no box inside.
 */
export function HomeSection({
    title,
    icon: Icon,
    right,
    viewAll,
    children,
    flush,
}: {
    /** ReactNode, not a string: a section whose `right` carries a count puts the words for it in
     *  here as `sr-only`, since the pill beside the heading names nothing (components/count-pill.tsx). */
    title: ReactNode;
    icon?: LucideIcon;
    /** Attention the heading itself carries — an unread pill, not a control. */
    right?: ReactNode;
    viewAll?: { label: string; href: string };
    children: ReactNode;
    /** Drop the card's padding when its body is a {@link List}: the rows carry their own. */
    flush?: boolean;
}) {
    return (
        <section className="pt-2">
            <div className="mb-2 flex flex-wrap items-center gap-x-2 px-1">
                <span className="flex min-w-0 max-w-max grow basis-[12em] items-center gap-2">
                    {Icon && <Icon className="size-4.5 shrink-0 text-primary" aria-hidden />}
                    <Heading as="h2" variant="section" className="min-w-0 flex-1 break-words">
                        {title}
                    </Heading>
                </span>
                {(right || viewAll) && (
                    <span className="ml-auto flex shrink-0 items-center gap-2">
                        {right}
                        {viewAll && (
                            <ViewAllLink {...viewAll} />
                        )}
                    </span>
                )}
            </div>
            <Card className={flush ? undefined : 'p-4 sm:px-5'}>{children}</Card>
        </section>
    );
}
