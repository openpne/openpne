import { Link } from '@inertiajs/react';
import { MessageCircle, Users, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { CountBadge } from '@/components/entry-row';
import { OwnPartMark } from '@/components/own-part-mark';
import type { OwnPart } from '@/pages/community/types';
import { commentsPhrase, participantsPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';

export interface BoardCardRow {
    id: number;
    href: string;
    name: string;
    /** The date slot: a `<Timestamp>` / `<CivilDate>`, with whatever label the board gives it. */
    date: ReactNode;
    commentCount: number;
    /** Events only; a topic has no roster to count. */
    participantCount?: number;
    part?: OwnPart | null;
}

/**
 * Title-first rather than the canonical EntryRow: inside a section about one group the question is
 * what is being discussed, not who is posting. Below `sm` the title has its line to itself: a labelled date
 * beside it would leave a phone a few letters of the name.
 */
export function BoardCards({ rows, icon: Icon }: { rows: BoardCardRow[]; icon: LucideIcon }) {
    const t = useT();

    return (
        <ul className="space-y-2">
            {rows.map((row) => (
                <li key={row.id}>
                    <Link
                        href={row.href}
                        className="block rounded-xl border border-border px-3.5 py-3 transition-colors hover:bg-muted/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <div className="flex min-w-0 flex-wrap items-center gap-x-3 sm:gap-x-2">
                            <span className="flex min-w-0 flex-1 basis-full items-center gap-2 sm:basis-[8em]">
                                <Icon className="size-4 shrink-0 text-primary" aria-hidden />
                                <span className="min-w-0 truncate text-base text-foreground">{row.name}</span>
                            </span>
                            <span className="mt-1 max-w-full text-xs text-muted-foreground sm:mt-0 sm:ml-auto">{row.date}</span>
                            {(row.part || row.commentCount > 0 || (row.participantCount ?? 0) > 0) && (
                                <span className="mt-1 flex max-w-full flex-wrap items-center gap-x-3 text-xs text-muted-foreground sm:basis-full">
                                    <OwnPartMark part={row.part} />
                                    <CountBadge
                                        icon={MessageCircle}
                                        count={row.commentCount}
                                        srLabel={commentsPhrase(t, row.commentCount)}
                                    />
                                    <CountBadge
                                        icon={Users}
                                        count={row.participantCount ?? 0}
                                        srLabel={participantsPhrase(t, row.participantCount ?? 0)}
                                    />
                                </span>
                            )}
                        </div>
                    </Link>
                </li>
            ))}
        </ul>
    );
}
