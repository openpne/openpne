import { Link } from '@inertiajs/react';
import { Bookmark, BookmarkX, CalendarCheck, CalendarPlus, Check, Link as LinkIcon, ListTodo, NotebookPen, Pencil, Reply, Trash2, X } from 'lucide-react';
import { type ReactNode, useRef } from 'react';
import { AiChip } from '@/components/ai-chip';
import { speakerName } from '@/components/speaker-name';
import { useAtRest } from '@/components/chat-list';
import { Avatar } from '@/components/avatar';
import { Timestamp } from '@/components/timestamp';
import { EditedMark } from '@/components/edited-mark';
import { EntityText } from '@/components/entity-text';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { LinkCard } from '@/components/link-card';
import { isSticker, SentSticker } from '@/components/stickers/sent-sticker';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Polls } from '@/components/polls/poll';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import type { ChatReactionChip } from '@/lib/chat/types';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';
import { useCopyLink } from '@/lib/use-copy-link';
import { useLongPress } from '@/lib/use-long-press';
import { cn } from '@/lib/utils';
import { messageLink } from './message-sheet';
import { canCopyLink, rowSheetOpens } from '@/components/row/row-sheet';
import { ICON_BUTTON, quickReactions, ReactionAdd, ReactionChips, ReactionPickerGrid } from '@/components/reactions/reaction-bar';
import { PRESS_ROW, REVEAL_ROW, RevealBar } from '@/components/row/reveal-bar';
import type { TalkMessage, TalkReplyReference } from './types';
import type { ReactionOption } from '@/lib/reactions/types';

/**
 * The excerpt is bounded server-side (`ChatPreview`); the visible cut is this line's `truncate`.
 * The button carries no `aria-label`: one would override the name built from the sr-only prefix, the
 * author and the excerpt, leaving every reply header reading as the same "go to" button.
 */
function ReplyHeader({ reference, onJump }: { reference: TalkReplyReference; onJump: (parent: { id: number; cursor: string }) => void }) {
    const t = useT();

    /**
     * `top-1/2` puts the arm at the middle of one line, and the reference is one line by
     * construction — let the excerpt wrap and the arm lands at the middle of the block instead.
     */
    const elbow = (
        <span aria-hidden className="relative w-10 shrink-0">
            <span className="absolute top-1/2 -bottom-1 left-1/2 right-0 rounded-tl-md border-t-2 border-l-2 border-muted-foreground/40 transition-colors group-hover/reply:border-muted-foreground motion-reduce:transition-none" />
        </span>
    );

    if (reference.deleted) {
        return (
            <div className="mb-1 flex items-stretch gap-2 text-xs text-muted-foreground">
                {elbow}
                <span className="flex items-center italic">{t('Deleted message')}</span>
            </div>
        );
    }

    return (
        // `cursor-pointer` because this button is a line of muted text: the app's chrome'd buttons
        // keep the arrow they are born with, and this is the exception.
        <button
            data-under-bar
            type="button"
            onClick={() => onJump({ id: reference.id, cursor: reference.cursor })}
            className="group/reply mb-1 flex w-full cursor-pointer items-stretch gap-2 rounded text-left text-xs text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring motion-reduce:transition-none"
        >
            <span className="sr-only select-none">{t('Go to the replied message')}: </span>
            {elbow}
            <span className="flex min-w-0 flex-1 items-center gap-1.5">
                {/* The excerpt gives way before the name does. */}
                <span className="min-w-0 truncate">{reference.author?.name ?? t('%Withdrawn_member%')}</span>
                <AiChip isAi={reference.author?.isAi ?? false} />
                {reference.thumbnailUrl !== null && (
                    <img src={reference.thumbnailUrl} alt="" className="size-5 shrink-0 rounded object-cover" />
                )}
                <span className="min-w-0 shrink-[999] truncate">{reference.excerpt}</span>
            </span>
        </button>
    );
}

/**
 * The chips are the message's own with whatever tap is still on the wire drawn over them, both owned
 * by the page since a tap outlives the row it was made on.
 */
export interface TalkRowReactions {
    chips: ChatReactionChip[];
    vocabulary: ReactionOption[];
    /** Reacting is speaking in the room: a reader who may not post sees the chips and cannot move them. */
    canReact: boolean;
    onToggle: (emoji: string, mine: boolean) => void;
    onShowReactors: (emoji?: string) => void;
    reactorsUrl: string;
}

export interface TalkRowCalendar {
    /** The day and time read out of the message, offered under it. Without one the action is in the bar and the sheet alone. */
    when: string | null;
    onAdd: () => void;
}

export interface TalkRowTodo {
    /** The day read out of the message, offered under it as a calendar's is. */
    due: string | null;
    onAdd: () => void;
}

/** While messages are chosen to be kept, a press anywhere on the row chooses it. */
export interface TalkRowChoice {
    chosen: boolean;
    /** Null where the message holds nothing to keep. */
    onToggle: (() => void) | null;
}

/**
 * `data-ack` also holds the bar out while an answer is showing ({@see RevealBar}), so a click that
 * leaves the row does not fade the check it earned.
 */
function CopyLinkButton({ messageId }: { messageId: number }) {
    const t = useT();
    const { ack, copy } = useCopyLink();

    return (
        <>
            <Tip label={t('Copy link')}>
                <button
                    type="button"
                    data-ack={ack ?? undefined}
                    onClick={() => copy(messageLink(messageId))}
                    className={ICON_BUTTON}
                >
                    {ack === 'copied' ? (
                        <Check className="size-4 text-success" aria-hidden />
                    ) : ack === 'failed' ? (
                        <X className="size-4 text-destructive" aria-hidden />
                    ) : (
                        <LinkIcon className="size-4" aria-hidden />
                    )}
                </button>
            </Tip>
            {/* Beside the control rather than inside it: a button's subtree is presentational by the
                ARIA spec, and the region stays in the tree whether or not it has words. */}
            <span aria-live="polite" className="sr-only">
                {ack === 'copied' ? t('Link copied.') : ack === 'failed' ? t('The link could not be copied.') : null}
            </span>
        </>
    );
}

/** Most of what a row is made of, so a row at rest goes without. */
function AwakeBar({ children }: { children: ReactNode }) {
    return useAtRest() ? null : <RevealBar>{children}</RevealBar>;
}

export function TalkMessageRow({
    message,
    groupId,
    onEdit,
    onDelete,
    onOpenActions,
    onReply,
    saved,
    onToggleSaved,
    calendar,
    todo,
    keep = null,
    choice = null,
    onJumpToReply,
    canReply,
    highlighted = false,
    grouped = false,
    separatorAbove = false,
    reactions,
}: {
    message: TalkMessage;
    groupId: number;
    onEdit: () => void;
    onDelete: (id: number) => void;
    onOpenActions: (row: HTMLElement) => void;
    onReply: () => void;
    /** Whether the viewer put it aside to read later. */
    saved: boolean;
    onToggleSaved: () => void;
    /** Null where the viewer may not write in the group's calendar. */
    calendar: TalkRowCalendar | null;
    todo: TalkRowTodo | null;
    /** Null where the viewer has neither a topic nor a diary to make of it. */
    keep?: { label: string; onKeep: () => void } | null;
    choice?: TalkRowChoice | null;
    onJumpToReply: (parent: { id: number; cursor: string }) => void;
    /** Whether the viewer may post, and so start a reply. Not the message's own fact like canDelete. */
    canReply: boolean;
    highlighted?: boolean;
    grouped?: boolean;
    /** Whether a heading or the unread line stands above this row and already holds its space; such a
     *  row can never be `grouped`. True on the list's first row, always, which keeps a margin off the
     *  first child. */
    separatorAbove?: boolean;
    reactions: TalkRowReactions;
}) {
    const t = useT();
    const author = message.author;
    const hasBody = message.body.trim() !== '';
    const asSticker = isSticker(message);
    const row = useRef<HTMLDivElement>(null);
    // An empty vocabulary is reactions switched off: no way to add, wherever the row offers one.
    const canReact = reactions.canReact && reactions.vocabulary.length > 0;
    const pressOpens = rowSheetOpens({
        body: message.body,
        chips: reactions.chips,
        canReact,
        onShowReactors: reactions.onShowReactors,
        onReply: canReply ? () => {} : undefined,
        save: true,
        onDelete: message.canDelete ? () => {} : undefined,
        link: () => '',
    });
    const press = useLongPress(() => onOpenActions(row.current!), { enabled: pressOpens && choice === null });

    const content = (
        <>
            {/* Trimmed rather than compared to '': an upgraded body may be whitespace, and an empty
                paragraph would leave its height behind. */}
            {asSticker && <SentSticker of={message} className={cn(!grouped && 'mt-1')} />}
            {hasBody && !asSticker && (
                <p className={cn('whitespace-pre-wrap break-words', !grouped && 'mt-1')}>
                    <EntityText text={message.body} mentions={message.mentions} />
                    <EditedMark at={message.editedAt} className="ml-1" />
                </p>
            )}
            {(!hasBody || asSticker) && message.editedAt !== null && (
                <p>
                    <EditedMark at={message.editedAt} />
                </p>
            )}
            <LinkCard card={message.linkCard} control={message.linkCardControl} className="mt-2" />
            <YoutubeVideos videos={message.videos} className="mt-2" />
            <Polls of={message} className="mt-2" />
            <ImageGrid images={message.images} variant="boxed" className={hasBody ? 'mt-2' : grouped ? undefined : 'mt-1'} />
            <FileChips files={message.files} className="mt-2" />
            {saved && (
                <p className="mt-1 text-xs">
                    <Link href="/groups/saved" className="inline-flex min-h-6 items-center gap-1 text-link hover:underline">
                        <Bookmark className="size-3.5 shrink-0" aria-hidden />
                        {t('Read later')}
                    </Link>
                </p>
            )}
            {message.calendarEntry !== null ? (
                <p className="mt-1 text-xs">
                    <Link href={`/groups/${groupId}/calendar?day=${message.calendarEntry.day}`} className="inline-flex min-h-6 max-w-full items-center gap-1 text-link hover:underline">
                        <CalendarCheck className="size-3.5 shrink-0" aria-hidden />
                        <span className="truncate">{t('In the calendar: :title', { title: message.calendarEntry.title })}</span>
                    </Link>
                </p>
            ) : (
                calendar !== null &&
                calendar.when !== null && (
                    <Button variant="outline" size="sm" className="mt-1.5 max-w-full" onClick={calendar.onAdd}>
                        <CalendarPlus className="size-4 shrink-0" aria-hidden />
                        <span className="truncate">{t('Add :when to the calendar', { when: calendar.when })}</span>
                    </Button>
                )
            )}
            {message.todo !== null ? (
                <p className="mt-1 text-xs">
                    <Link href={`/groups/${groupId}/todo#todo-${message.todo.id}`} className="inline-flex min-h-6 max-w-full items-center gap-1 text-link hover:underline">
                        <ListTodo className="size-3.5 shrink-0" aria-hidden />
                        <span className="truncate">{t(message.todo.done ? 'To-do, done: :title' : 'To-do: :title', { title: message.todo.title })}</span>
                    </Link>
                </p>
            ) : (
                todo !== null &&
                todo.due !== null && (
                    <Button variant="outline" size="sm" className="mt-1.5 max-w-full" onClick={todo.onAdd}>
                        <ListTodo className="size-4 shrink-0" aria-hidden />
                        <span className="truncate">{t('Add to the to-dos, by :day', { day: todo.due })}</span>
                    </Button>
                )
            )}
            {message.keptTopics.map((topic) => (
                <p key={topic.id} className="mt-1 text-xs">
                    <Link href={`/topics/${topic.id}`} className="inline-flex min-h-6 max-w-full items-center gap-1 text-link hover:underline">
                        <CONTENT_KINDS.topic.icon className="size-3.5 shrink-0" aria-hidden />
                        <span className="truncate">{t('Kept in a %topic%: :title', { title: topic.name })}</span>
                    </Link>
                </p>
            ))}
            <ReactionChips
                chips={reactions.chips}
                vocabulary={reactions.vocabulary}
                onToggle={reactions.canReact ? reactions.onToggle : undefined}
                onShowReactors={reactions.onShowReactors}
                reactorsUrl={reactions.reactorsUrl}
            />
        </>
    );

    // Never empty: whoever may read a message, a non-member of an Everyone room included, may put it aside and take its address.
    const actions = choice === null && (
        <AwakeBar>
            {canReact && (
                <>
                    {/* A short way for the mouse alone, so a screen reader and the keyboard are left out: the
                        button after it offers the same, and each row would say three toggles more, two of
                        them of one name beside the emoji's own chip. */}
                    <div aria-hidden className="flex items-center gap-1 pointer-coarse:hidden">
                        <ReactionPickerGrid
                            chips={reactions.chips}
                            vocabulary={quickReactions(reactions.vocabulary)}
                            onPick={reactions.onToggle}
                            size="chip"
                            byMouseOnly
                            buttonClassName="size-8 text-base"
                        />
                    </div>
                    <ReactionAdd chips={reactions.chips} vocabulary={reactions.vocabulary} onPick={reactions.onToggle} />
                </>
            )}
            {canReply && (
                <Tip label={t('Reply')}>
                    <button type="button" onClick={onReply} className={ICON_BUTTON}>
                        <Reply className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
            <Tip label={saved ? t('Take out of Read later') : t('Read later')}>
                <button type="button" onClick={onToggleSaved} className={ICON_BUTTON}>
                    {saved ? <BookmarkX className="size-4" aria-hidden /> : <Bookmark className="size-4" aria-hidden />}
                </button>
            </Tip>
            {calendar !== null && message.calendarEntry === null && (
                <Tip label={t('Add to the calendar')}>
                    <button type="button" onClick={calendar.onAdd} className={ICON_BUTTON}>
                        <CalendarPlus className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
            {todo !== null && message.todo === null && (
                <Tip label={t('Add to the to-dos')}>
                    <button type="button" onClick={todo.onAdd} className={ICON_BUTTON}>
                        <ListTodo className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
            {keep !== null && (
                <Tip label={keep.label}>
                    <button type="button" onClick={keep.onKeep} className={ICON_BUTTON}>
                        <NotebookPen className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
            {message.canEdit && (
                <Tip label={t('Edit message')}>
                    <button type="button" onClick={onEdit} className={ICON_BUTTON}>
                        <Pencil className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
            {canCopyLink() && (
                // The address the sheet offers a thumb, one click here: text is the cursor's to
                // select, so of the two copies only the link earns a place in the bar.
                <CopyLinkButton messageId={message.id} />
            )}
            {message.canDelete && (
                // On a touch screen this button is a screen reader's only delete, heard once per row.
                <Tip label={t('Delete message')}>
                    <button
                        type="button"
                        onClick={() => onDelete(message.id)}
                        className={cn(ICON_BUTTON, 'hover:bg-destructive-tint/10 hover:text-destructive')}
                    >
                        <Trash2 className="size-4" aria-hidden />
                    </button>
                </Tip>
            )}
        </AwakeBar>
    );

    return (
        // The id is the scroll anchor "load older" holds while the page grows above it.
        <div
            ref={row}
            role="listitem"
            tabIndex={-1}
            data-talk-message-id={message.id}
            {...press}
            className={cn(
                REVEAL_ROW,
                PRESS_ROW,
                // `isolate` keeps the highlight layer's negative depth inside the row: it is meant to
                // sit under the words and over whatever the row itself paints, not under the list.
                'isolate px-4 outline-none sm:px-5',
                // The space between turns is a margin rather than padding, so the tint under the
                // pointer wraps the words evenly and the gap between two turns stays untinted.
                'py-1',
                !grouped && !separatorAbove && 'mt-3',
                // `hover:` is a hover-capable query, so a finger leaves no tint stuck behind it.
                'transition-colors duration-100 hover:bg-muted',
            )}
        >
            {/* 8% keeps the author link at AA over the hover tint; only the removal fades, since
                `duration-0` on the lit arm keeps the emphasis from easing in over the second the
                reader is looking for the row. */}
            <span
                aria-hidden
                className={cn(
                    'pointer-events-none absolute inset-0 -z-10 bg-tint/8 transition-opacity motion-reduce:transition-none',
                    highlighted || choice?.chosen ? 'opacity-100 duration-0' : 'opacity-0 duration-1000',
                )}
            />
            {/* Rows are named as well as columns: with only the column fixed, the face would be
                auto-placed into the first row with room for it, which is the reference's. */}
            {choice !== null && (
                // Over the whole row, whose links and buttons are out of reach meanwhile.
                <label className={cn('absolute inset-0 z-10', choice.onToggle !== null && 'cursor-pointer')}>
                    <span className="sr-only select-none">
                        {author ? markedName(author.name, author.isAi, t) : t('%Withdrawn_member%')}: {hasBody ? message.body : t('Image')}
                    </span>
                    <input
                        type="checkbox"
                        checked={choice.chosen}
                        disabled={choice.onToggle === null}
                        onChange={() => choice.onToggle?.()}
                        className="absolute inset-0 size-full appearance-none outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
                    />
                </label>
            )}
            <div inert={choice !== null} className={cn('grid grid-cols-[2.5rem_1fr] gap-x-2', choice !== null && choice.onToggle === null && 'opacity-50')}>
                {/* Above the author header, and why a reply never groups (lib/chat/message-grouping):
                    the reference needs the header under it to say who is answering. */}
                {message.inReplyTo !== null && (
                    // Across both columns, with a gutter of its own (ReplyHeader): the width is
                    // declared twice and the two have to agree.
                    <div className="col-span-2 col-start-1 row-start-1 min-w-0">
                        <ReplyHeader reference={message.inReplyTo} onJump={onJumpToReply} />
                    </div>
                )}
                <div className="col-start-1 row-start-2">
                    {choice !== null ? (
                        // In the face's place and not beside it, so that no line breaks anew and the page stays where it was.
                        <span className={cn('flex justify-center', !grouped && 'h-10 items-center')}>
                            <span className={cn('flex size-6 items-center justify-center rounded-full border-2', choice.chosen ? 'border-primary bg-primary text-primary-foreground' : 'border-input bg-background', choice.onToggle === null && 'invisible')}>
                                {choice.chosen && <Check className="size-4" strokeWidth={3} aria-hidden />}
                            </span>
                        </span>
                    ) : grouped ? (
                        // `aria-hidden`, because a screen reader is told rather than shown: a folded
                        // row speaks its author and its time below. Neither is in a copy
                        // across rows, which carries only what the reader sees.
                        <span
                            aria-hidden
                            className="block text-right text-xs leading-6 text-muted-foreground tabular-nums opacity-0 transition-opacity group-hover:opacity-100 group-has-[:focus-visible]:opacity-100 motion-reduce:transition-none"
                        >
                            <Timestamp at={message.createdAt} preset="clockTime" outOfCopy />
                        </span>
                    ) : (
                        <Avatar
                            id={author?.id ?? 0}
                            name={author?.name ?? ''}
                            src={author?.imageUrl ?? null}
                            color={author?.avatarColor ?? null}
                            isAi={author?.isAi ?? false}
                            size="md"
                            decorative
                        />
                    )}
                </div>
                <div className="col-start-2 row-start-2 min-w-0">
                    {grouped ? (
                        <>
                            <span className="sr-only select-none">
                                {author ? markedName(author.name, author.isAi, t) : t('%Withdrawn_member%')}, <Timestamp at={message.createdAt} preset="clockTime" />
                            </span>
                            {content}
                        </>
                    ) : (
                        <>
                            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                {author ? (
                                    <Link href={`/member/${author.id}`} className={cn(speakerName, 'truncate hover:underline')}>
                                        {author.name}
                                    </Link>
                                ) : (
                                    <span className="truncate">{t('%Withdrawn_member%')}</span>
                                )}
                                <AiChip isAi={author?.isAi ?? false} />
                                <Timestamp at={message.createdAt} preset="clockTime" className="shrink-0" />
                            </div>
                            {content}
                        </>
                    )}
                </div>
            </div>
            {actions}
        </div>
    );
}
