import { Link } from '@inertiajs/react';
import { Avatar } from '@/components/avatar';
import { KindMark } from '@/components/kind-mark';
import { Timestamp } from '@/components/timestamp';
import { UnreadDot, UnreadLabel, unreadTextClass } from '@/components/unread';
import { CONTENT_KINDS, type ContentKind } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface FeedActor {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface FeedItem {
    id: string;
    kind: string;
    /** Null on an unknown kind or a row missing its id; a target removed since keeps its mark. */
    contentKind: ContentKind | null;
    reason: string | null;
    /** Already translated: the sentence is resolved server-side so both surfaces share one source. */
    label: string;
    /** What the row is about as it reads now, a title on its own line above; null once the reader cannot open it. */
    excerpt: string | null;
    createdAt: string;
    read: boolean;
    actor: FeedActor | null;
}

/** They tell of no member, on purpose or since there is none, and the blank face would read as a withdrawn one's. */
const OF_NOBODY = new Set(['group_event_place_given', 'group_join_approved']);

/** A title, and when or where on lines of their own. */
const THREE_LINES = new Set(['group_event_arrangements_changed', 'group_event_place_given', 'group_todo_put_in_charge']);

export function NotificationRow({ item }: { item: FeedItem }) {
    const t = useT();
    const OwnMark = item.contentKind !== null && OF_NOBODY.has(item.kind) ? CONTENT_KINDS[item.contentKind].icon : null;

    return (
        <Link
            method="post"
            as="button"
            href={`/notifications/${item.id}/open`}
            className="flex min-h-11 w-full items-center gap-3 px-4 py-3 text-left text-foreground sm:px-5 transition-colors hover:bg-muted/40 active:bg-muted/60"
        >
            {OwnMark === null ? (
                <Avatar
                    id={item.actor?.id ?? 0}
                    name={item.actor?.name ?? t('%Withdrawn_member%')}
                    src={item.actor?.imageUrl ?? null}
                    color={item.actor?.avatarColor ?? null}
                    isAi={item.actor?.isAi ?? false}
                    size="md"
                    decorative
                />
            ) : (
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground" aria-hidden>
                    <OwnMark className="size-5" />
                </span>
            )}
            <span className="min-w-0 flex-1">
                {item.contentKind && <KindMark kind={item.contentKind} className="mb-0.5" />}
                <span className={cn('block text-sm', unreadTextClass(!item.read))}>
                    {!item.read && <UnreadLabel />}
                    {item.label}
                </span>
                {item.excerpt !== null && (
                    <span
                        className={cn(
                            'whitespace-pre-line break-words text-sm text-muted-foreground',
                            THREE_LINES.has(item.kind) ? 'line-clamp-3' : 'line-clamp-2',
                        )}
                    >
                        {item.excerpt}
                    </span>
                )}
                <Timestamp at={item.createdAt} preset="relative" className="block text-xs text-muted-foreground" />
            </span>
            {!item.read && <UnreadDot />}
        </Link>
    );
}
