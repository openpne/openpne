import { AiChip } from '@/components/ai-chip';
import { speakerName } from '@/components/speaker-name';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Polls } from '@/components/polls/poll';
import { Link, router } from '@inertiajs/react';
import { MessageCircle, Pencil, Trash2 } from 'lucide-react';
import { type MouseEvent, useRef } from 'react';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { Avatar } from '@/components/avatar';
import { pageLanded } from '@/lib/page-landing';
import { xsrfHeader } from '@/lib/csrf';
import { showOnItsWay } from '@/lib/visit-mark';
import { withoutReply } from './edited-post';
import { useConfirm } from '@/components/confirm-dialog';
import { CountBadge } from '@/components/entry-row';
import { Timestamp } from '@/components/timestamp';
import { EditedMark } from '@/components/edited-mark';
import { EntityText } from '@/components/entity-text';
import { ICON_BUTTON, ReactionAdd, RowReactionChips, type RowReactions } from '@/components/reactions/reaction-bar';
import { PRESS_ROW, REVEAL_ROW, RevealBar } from '@/components/row/reveal-bar';
import { rowSheetOpens } from '@/components/row/row-sheet';
import { Tip } from '@/components/ui/tooltip';
import { repliesPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { spent } from '@/lib/spent-page';
import { tapPutsAway } from '@/lib/tap-puts-away';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { useLongPress } from '@/lib/use-long-press';
import { cn } from '@/lib/utils';
import type { TimelinePostEntry } from './types';

interface TimelinePostCardProps {
    post: TimelinePostEntry;
    reactions: RowReactions;
    onEdit?: () => void;
    /** Absent where the page raises no sheet; given, a press hands over the row for focus to return to. */
    onOpenActions?: (row: HTMLElement) => void;
}

/** What answers a press inside a row; a poll does as a whole, so that missing a choice by a little does not leave the page. */
const ACTS_ON_ITS_OWN = 'a, button, input, label, video, audio, iframe, [role="group"]';

/**
 * Takes a reply off the page it is on, which may hold more of the thread than the server would draw again.
 * False when the server did not take it, and the ordinary visit then says why.
 */
async function deletedInPlace(id: number, status: string): Promise<boolean> {
    const arrived = showOnItsWay();
    const response = await fetch(`/timeline/delete/${id}`, { method: 'POST', headers: { ...xsrfHeader(), Accept: 'application/json' }, credentials: 'same-origin' }).catch(() => null);
    arrived();
    if (response === null || !response.ok) {
        return false;
    }
    const row = document.getElementById(`timeline-${id}`);
    const beside = (row?.nextElementSibling ?? row?.previousElementSibling)?.id;
    await pageLanded();
    router.replace({
        preserveScroll: true,
        preserveState: true,
        props: (props) => ({ ...withoutReply(props, id), flash: { status, error: null } }),
        // The row took the focus with it.
        onFinish: () => beside && document.getElementById(beside)?.focus({ preventScroll: true }),
    });

    return true;
}

/** One question and one route for a post or a reply, whether asked from the row's bar, the page's sheet or the header's menu. */
export function useDeleteTimelinePost() {
    const t = useT();
    const confirm = useConfirm();

    return async (post: TimelinePostEntry, opener: HTMLElement | null = null, kind: 'post' | 'reply' = 'post') => {
        const confirmed = await confirm({
            title: kind === 'reply' ? t('Delete this reply?') : t('Delete this post?'),
            description: post.deletesAsAdministrator ? t('As an administrator, you are deleting what :name wrote.', { name: post.author.name }) : undefined,
            confirmLabel: t('Delete'),
            danger: true,
            opener,
        });
        if (confirmed) {
            if (kind === 'reply' && (await deletedInPlace(post.id, t('Reply deleted.')))) {
                return;
            }
            // Only the post's own page goes with it; a list is still there to go back to.
            if (window.location.pathname === `/timeline/${post.id}`) {
                router.post(`/timeline/delete/${post.id}`, {}, spent());
            } else {
                router.post(`/timeline/delete/${post.id}`);
            }
        }
    };
}

export function TimelinePostCard({ post, reactions, onEdit, onOpenActions }: TimelinePostCardProps) {
    const t = useT();
    const row = useRef<HTMLLIElement>(null);
    const detail = useRef<HTMLAnchorElement>(null);
    const press = useLongPress(() => onOpenActions?.(row.current!), {
        enabled:
            onOpenActions !== undefined &&
            rowSheetOpens({ body: post.body, chips: reactions.chips, canReact: reactions.onToggle !== undefined, onShowReactors: reactions.onShowReactors, onDelete: post.canDelete ? () => {} : undefined, link: () => '' }),
    });
    const deletePost = useDeleteTimelinePost();

    // Under a finger the row itself opens the post, whose own link is one small line of it. Not with a cursor, which selects text here.
    const openPost = ({ target, currentTarget }: MouseEvent<HTMLElement>) => {
        // React also hands up what is pressed in a dialog or a picture viewer drawn elsewhere.
        if (hasCoarsePointer() && !tapPutsAway() && target instanceof Element && currentTarget.contains(target) && target.closest(ACTS_ON_ITS_OWN) === null) {
            detail.current?.click();
        }
    };

    return (
        <li ref={row} tabIndex={-1} {...press} onClick={openPost} className={cn(REVEAL_ROW, PRESS_ROW, 'space-y-2 px-4 py-4 text-foreground outline-none sm:px-5')}>
            {((reactions.onToggle !== undefined && reactions.chips.length === 0) || post.canDelete) && (
                <RevealBar>
                    {/* With chips the add button stands at their end; two of the same name on one row would be one too many. */}
                    {reactions.onToggle !== undefined && reactions.chips.length === 0 && <ReactionAdd chips={reactions.chips} vocabulary={reactions.vocabulary} onPick={reactions.onToggle} />}
                    {post.canEdit && onEdit !== undefined && (
                        <Tip label={t('Edit')}>
                            <button type="button" onClick={() => onEdit()} className={ICON_BUTTON}>
                                <Pencil className="size-4" aria-hidden />
                            </button>
                        </Tip>
                    )}
                    {post.canDelete && (
                        <Tip label={t('Delete')}>
                            <button type="button" onClick={() => void deletePost(post)} className={cn(ICON_BUTTON, 'hover:bg-destructive-tint/10 hover:text-destructive')}>
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        </Tip>
                    )}
                </RevealBar>
            )}
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm">
                <div className="flex min-w-0 max-w-max grow basis-34 items-center gap-2">
                    <Link href={`/member/${post.author.id}/timeline`} className="flex min-w-0 items-center gap-2 text-foreground hover:underline">
                        <Avatar id={post.author.id} name={post.author.name} src={post.author.imageUrl} color={post.author.avatarColor} isAi={post.author.isAi} size="md" decorative />
                        <span className={cn(speakerName, 'truncate')}>{post.author.name}</span>
                    </Link>
                    <AiChip isAi={post.author.isAi} />
                </div>
                <div className="ml-auto flex max-w-full shrink-0 flex-wrap items-center justify-end gap-x-2 text-muted-foreground">
                    {/* Described, since a time alone does not tell a screen reader that this is the way to answer. */}
                    <Link ref={detail} href={`/timeline/${post.id}`} aria-description={t('View this %activity% post')} className="touch-room-2 flex items-center gap-x-2 hover:text-foreground hover:underline">
                        <CountBadge icon={MessageCircle} count={post.replyCount} srLabel={repliesPhrase(t, post.replyCount)} />
                        <Timestamp at={post.createdAt} preset="relative" />
                    </Link>
                    <EditedMark at={post.editedAt} />
                </div>
            </div>
            <p className="whitespace-pre-wrap break-words">
                <EntityText text={post.body} mentions={post.mentions} tags={post.tags} />
            </p>
            <LinkCard card={post.linkCard} control={post.linkCardControl} />
            <YoutubeVideos videos={post.videos} />
            <Polls of={post} />
            <ImageGrid images={post.images} variant="post" />
            <FileChips files={post.files} className="mt-2" />
            <RowReactionChips reactions={reactions} />
        </li>
    );
}
