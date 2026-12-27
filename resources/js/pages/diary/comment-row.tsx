import { Trash2 } from 'lucide-react';
import { useRef } from 'react';
import { AiChip } from '@/components/ai-chip';
import { speakerName } from '@/components/speaker-name';
import { Avatar } from '@/components/avatar';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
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
import { UserText } from '@/components/user-text';
import { useT } from '@/lib/i18n';
import { useLongPress } from '@/lib/use-long-press';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import type { DiaryComment } from './types';

/** A row of its own rather than markup inside the page, so a test can render it. */
export function DiaryCommentRow({
    comment,
    linkAuthor = true,
    onDelete,
    reactions,
    onOpenActions,
    highlighted = false,
}: {
    comment: DiaryComment;
    /** False for a guest, whom a commenter's profile may send to the login wall. */
    linkAuthor?: boolean;
    onDelete: (id: number) => void;
    reactions: RowReactions;
    onOpenActions?: (row: HTMLElement) => void;
    /** The comment the address named, for a moment. */
    highlighted?: boolean;
}) {
    const t = useT();
    const row = useRef<HTMLLIElement>(null);
    const press = useLongPress(() => onOpenActions?.(row.current!), {
        enabled:
            onOpenActions !== undefined &&
            rowSheetOpens({ body: comment.body, chips: reactions.chips, canReact: reactions.onToggle !== undefined, onShowReactors: reactions.onShowReactors, onDelete: comment.deletable ? () => {} : undefined, link: undefined }),
    });

    return (
        <li ref={row} id={`comment-${comment.id}`} tabIndex={-1} {...press} className={cn(REVEAL_ROW, PRESS_ROW, 'scroll-mt-below-place-2 px-4 py-4 outline-none transition-colors duration-1000 motion-reduce:transition-none sm:px-5', highlighted && 'bg-tint/8 duration-0')}>
            {((reactions.onToggle !== undefined && reactions.chips.length === 0) || comment.deletable) && (
                <RevealBar>
                    {/* With chips the add button stands at their end; two of the same name on one row would be one too many. */}
                    {reactions.onToggle !== undefined && reactions.chips.length === 0 && <ReactionAdd chips={reactions.chips} vocabulary={reactions.vocabulary} onPick={reactions.onToggle} />}
                    {comment.deletable && (
                        <Tip label={t('Delete')}>
                            <button type="button" onClick={() => onDelete(comment.id)} className={cn(ICON_BUTTON, 'hover:bg-destructive-tint/10 hover:text-destructive')}>
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </Tip>
                    )}
                </RevealBar>
            )}
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <Avatar id={comment.author?.id ?? 0} name={comment.author?.name ?? ''} src={comment.author?.imageUrl ?? null} color={comment.author?.avatarColor ?? null} isAi={comment.author?.isAi ?? false} size="md" decorative />
                <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2">
                    <span className={cn(yieldingName, 'flex items-center gap-2')}>
                        {comment.author && linkAuthor ? (
                            <Link href={`/member/${comment.author.id}`} className={cn(speakerName, 'truncate hover:underline')}>
                                {comment.author.name}
                            </Link>
                        ) : comment.author ? (
                            <span className={cn(speakerName, 'truncate')}>{comment.author.name}</span>
                        ) : (
                            <span className="truncate">{t('%Withdrawn_member%')}</span>
                        )}
                        <AiChip isAi={comment.author?.isAi ?? false} />
                    </span>
                    <span className="ml-auto flex shrink-0 items-center gap-2">
                        <span>#{comment.number}</span>
                        <Timestamp at={comment.createdAt} preset="relative" />
                    </span>
                </div>
            </div>
            {isSticker(comment) ? (
                <SentSticker of={comment} className="mt-1" />
            ) : (
                <p className="mt-1 whitespace-pre-wrap break-words">
                    <UserText text={comment.body} />
                </p>
            )}
            <LinkCard card={comment.linkCard} control={comment.linkCardControl} className="mt-1" />
            <YoutubeVideos videos={comment.videos} className="mt-1" />
            <Polls of={comment} className="mt-1" />
            <ImageGrid images={comment.images} variant="boxed" className="mt-1" />
            <FileChips files={comment.files} className="mt-1" />
            <RowReactionChips reactions={reactions} />
        </li>
    );
}
