import { Pencil, Trash2 } from 'lucide-react';
import { useRef } from 'react';
import { EditedMark } from '@/components/edited-mark';
import { AiChip } from '@/components/ai-chip';
import { speakerName } from '@/components/speaker-name';
import { EntityText } from '@/components/entity-text';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Polls } from '@/components/polls/poll';
import { ICON_BUTTON, ReactionAdd, RowReactionChips, type RowReactions } from '@/components/reactions/reaction-bar';
import { PRESS_ROW, REVEAL_ROW, RevealBar } from '@/components/row/reveal-bar';
import { rowSheetOpens } from '@/components/row/row-sheet';
import { isSticker, SentSticker } from '@/components/stickers/sent-sticker';
import { Timestamp } from '@/components/timestamp';
import { yieldingName } from '@/components/ui/surface';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { useLongPress } from '@/lib/use-long-press';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import type { TimelinePostEntry } from './types';

/**
 * A row of its own rather than markup inside the page, so a test can render it: a payload assertion
 * cannot see whether a reply's link card is drawn.
 */
export function TimelineReplyRow({
    reply,
    onEdit,
    onDelete,
    reactions,
    onOpenActions,
    highlighted = false,
}: {
    reply: TimelinePostEntry;
    onEdit?: () => void;
    onDelete: () => void;
    reactions: RowReactions;
    onOpenActions?: (row: HTMLElement) => void;
    /** The reader was sent to this one; the emphasis fades when it goes. */
    highlighted?: boolean;
}) {
    const t = useT();
    const row = useRef<HTMLLIElement>(null);
    const press = useLongPress(() => onOpenActions?.(row.current!), {
        enabled:
            onOpenActions !== undefined &&
            rowSheetOpens({ body: reply.body, chips: reactions.chips, canReact: reactions.onToggle !== undefined, onShowReactors: reactions.onShowReactors, onDelete: reply.canDelete ? () => {} : undefined, link: undefined }),
    });

    return (
        <li ref={row} id={`timeline-${reply.id}`} tabIndex={-1} {...press} className={cn(REVEAL_ROW, PRESS_ROW, 'scroll-mt-below-place-2 space-y-1 px-4 py-3 outline-none transition-colors duration-1000 motion-reduce:transition-none sm:px-5', highlighted && 'bg-tint/8 duration-0')}>
            {((reactions.onToggle !== undefined && reactions.chips.length === 0) || reply.canDelete) && (
                <RevealBar>
                    {/* With chips the add button stands at their end; two of the same name on one row would be one too many. */}
                    {reactions.onToggle !== undefined && reactions.chips.length === 0 && <ReactionAdd chips={reactions.chips} vocabulary={reactions.vocabulary} onPick={reactions.onToggle} />}
                    {reply.canEdit && onEdit !== undefined && (
                        <Tip label={t('Edit')}>
                            <button type="button" onClick={() => onEdit()} className={ICON_BUTTON}>
                                <Pencil className="size-4" aria-hidden />
                            </button>
                        </Tip>
                    )}
                    {reply.canDelete && (
                        <Tip label={t('Delete')}>
                            <button type="button" onClick={() => onDelete()} className={cn(ICON_BUTTON, 'hover:bg-destructive-tint/10 hover:text-destructive')}>
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </Tip>
                    )}
                </RevealBar>
            )}
            <div className="flex flex-wrap items-center gap-x-2 text-sm">
                <span className={cn(yieldingName, 'flex items-center gap-2')}>
                    <Link href={`/member/${reply.author.id}/timeline`} className={cn(speakerName, 'min-w-0 wrap-anywhere hover:underline')}>
                        {reply.author.name}
                    </Link>
                    <AiChip isAi={reply.author.isAi} />
                </span>
                <span className="ml-auto flex shrink-0 items-center gap-2 text-muted-foreground">
                    <Timestamp at={reply.createdAt} preset="relative" />
                    <EditedMark at={reply.editedAt} />
                </span>
            </div>
            {isSticker(reply) ? (
                <SentSticker of={reply} />
            ) : (
                <p className="whitespace-pre-wrap break-words">
                    <EntityText text={reply.body} mentions={reply.mentions} tags={reply.tags} />
                </p>
            )}
            <LinkCard card={reply.linkCard} control={reply.linkCardControl} />
            <YoutubeVideos videos={reply.videos} />
            <Polls of={reply} />
            <RowReactionChips reactions={reactions} />
        </li>
    );
}
