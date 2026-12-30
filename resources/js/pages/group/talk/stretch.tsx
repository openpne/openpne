import { Fragment, memo } from 'react';
import { ChatPart } from '@/components/chat-list';
import { ChatSeparators } from '@/components/chat-separators';
import { foldsInto } from '@/lib/chat/message-grouping';
import { separatorsAbove } from '@/lib/chat/separators';
import type { Stretch } from '@/lib/chat/stretches';
import type { ChatReactionChip } from '@/lib/chat/types';
import { useT } from '@/lib/i18n';
import { chipsWithPending, type PendingReactions } from '@/lib/reactions/overlay';
import type { SavedHere } from '@/lib/saved-messages';
import type { ReactionOption } from '@/lib/reactions/types';
import { useDateFormat } from '@/lib/use-date-format';
import { draftFrom } from '@/pages/group/calendar/from-message';
import { useWhen } from '@/pages/group/calendar/when';
import { askedIn } from '@/pages/group/todo/from-message';
import { useDueWords } from '@/pages/group/todo/todo-row';
import { keepable } from './keep/kept';
import { TalkMessageRow } from './message-row';
import type { TalkMessage, TalkUnreadDigest } from './types';
import { TalkUnreadDigestCard } from './unread-digest';

const NO_CHIPS: ChatReactionChip[] = [];

export interface RowHandlers {
    edit: (message: TalkMessage) => void;
    remove: (id: number) => void;
    openActions: (id: number, row: HTMLElement) => void;
    reply: (message: TalkMessage) => void;
    toggleSaved: (message: TalkMessage, saved: boolean) => void;
    addToCalendar: (message: TalkMessage) => void;
    addToTodos: (message: TalkMessage) => void;
    keep: (message: TalkMessage) => void;
    jumpToReply: (parent: { id: number; cursor: string }) => void;
    markAllRead: () => void;
    toggleReaction: (id: number, emoji: string, mine: boolean) => void;
    showReactors: (id: number, emoji?: string) => void;
}

/** Skipped by a page render only while every prop keeps its identity, so none may be built inline. */
const TalkRow = memo(function TalkRow({
    message,
    saved,
    chips,
    vocabulary,
    canPost,
    canAddToCalendar,
    canAddToTodos,
    keepLabel,
    chosen,
    today,
    groupId,
    highlighted,
    grouped,
    separatorAbove,
    handlers,
}: {
    message: TalkMessage;
    saved: boolean;
    chips: ChatReactionChip[];
    vocabulary: ReactionOption[];
    canPost: boolean;
    canAddToCalendar: boolean;
    canAddToTodos: boolean;
    /** Null where the viewer has nowhere to keep this message. */
    keepLabel: string | null;
    /** Null while no messages are being chosen. */
    chosen: boolean | null;
    today: string;
    groupId: number;
    highlighted: boolean;
    grouped: boolean;
    separatorAbove: boolean;
    handlers: RowHandlers;
}) {
    const date = useDateFormat();
    const when = useWhen();
    const dueWords = useDueWords();
    const addable = canAddToCalendar && message.calendarEntry === null && message.body.trim() !== '';
    const written = date.siteDay(message.createdAt) ?? today;
    const asked = canAddToTodos && message.body.trim() !== '' ? askedIn(message.body, written, today) : null;
    // What must be done by a day is no appointment, also once it is a to-do.
    const read = addable ? draftFrom(message.body, written, today) : null;

    return (
        <TalkMessageRow
            message={message}
            groupId={groupId}
            saved={saved}
            onToggleSaved={() => handlers.toggleSaved(message, !saved)}
            calendar={read === null ? null : { when: read.offered && asked?.offered !== true ? when.whole(read.draft) : null, onAdd: () => handlers.addToCalendar(message) }}
            todo={asked === null || message.todo !== null ? null : { due: asked.offered ? dueWords(asked.due!) : null, onAdd: () => handlers.addToTodos(message) }}
            keep={keepLabel === null || !keepable(message) ? null : { label: keepLabel, onKeep: () => handlers.keep(message) }}
            choice={chosen === null ? null : { chosen, onToggle: keepLabel !== null && keepable(message) ? () => handlers.keep(message) : null }}
            onEdit={() => handlers.edit(message)}
            onDelete={handlers.remove}
            onOpenActions={(row) => handlers.openActions(message.id, row)}
            onReply={() => handlers.reply(message)}
            onJumpToReply={handlers.jumpToReply}
            canReply={canPost}
            highlighted={highlighted}
            grouped={grouped}
            separatorAbove={separatorAbove}
            reactions={{
                chips,
                vocabulary,
                canReact: canPost,
                onToggle: (emoji, mine) => handlers.toggleReaction(message.id, emoji, mine),
                onShowReactors: (emoji) => handlers.showReactors(message.id, emoji),
                reactorsUrl: `/groups/${groupId}/talk/messages/${message.id}/reactions`,
            }}
        />
    );
});

/** Part of the list (lib/chat/stretches.ts), drawn again only when something in it changes: like the row's, no prop may be built inline for all of them. */
export const TalkStretch = memo(function TalkStretch({
    stretch,
    last,
    dividerId,
    digest,
    opened,
    endsTalk,
    pendingReactions,
    savedHere,
    ownKeepLabel,
    keepLabel,
    choosing,
    highlightId,
    ...row
}: {
    stretch: Stretch<TalkMessage>;
    /** Whether it ends the list. */
    last: boolean;
    /** The message under the unread line, when it is here. */
    dividerId: number | null;
    /** The catch-up card under that line. */
    digest: { digest: TalkUnreadDigest; marking: boolean } | null;
    /** The day the talk was opened on, when the message it opened at is here. */
    opened: { day: string; id: number } | null;
    /** Whether nothing newer follows, asked only for `opened`. */
    endsTalk: boolean;
    pendingReactions: PendingReactions;
    /** What was put aside or taken out on this page, over what the messages came with. */
    savedHere: SavedHere;
    /** The action's name on one's own messages, which a diary takes too. */
    ownKeepLabel: string | null;
    /** The same on everyone's. */
    keepLabel: string | null;
    choosing: ReadonlyMap<number, TalkMessage> | null;
    highlightId: number | null;
    vocabulary: ReactionOption[];
    canPost: boolean;
    canAddToCalendar: boolean;
    canAddToTodos: boolean;
    today: string;
    groupId: number;
    handlers: RowHandlers;
}) {
    const t = useT();
    const date = useDateFormat();
    const { messages, before } = stretch;
    const days = messages.map((message) => date.siteDay(message.createdAt));
    const dayBefore = before === undefined ? null : date.siteDay(before.createdAt);

    const silentDay = (at: number): string | null => {
        if (opened === null || opened.id !== messages[at]!.id || days[at] === opened.day) {
            return null;
        }
        const day = date.civilDate(opened.day, true);
        if (days[at]! > opened.day) {
            return t('Nothing was said on :day. This is what came next.', { day });
        }

        // Until something newer comes.
        return endsTalk && at === messages.length - 1 ? t('Nothing was said on :day or since. This is the newest message.', { day }) : null;
    };

    return (
        <ChatPart of={stretch} last={last}>
            {messages.map((message, index) => {
                const previous = index === 0 ? before : messages[index - 1];
                const opensDay = previous === undefined || days[index] !== (index === 0 ? dayBefore : days[index - 1]);
                const above = separatorsAbove({ opensDay, isUnreadBoundary: message.id === dividerId });
                // Whatever stands above the row holds its run open (message-grouping):
                // the row says again who is speaking.
                const silent = silentDay(index);
                const restartsHere = above.length > 0 || silent !== null;
        
                return (
                    <Fragment key={message.id}>
                        {silent !== null && <div role="listitem" className="px-4 py-4 text-center text-sm text-muted-foreground sm:px-5">{silent}</div>}
                        <ChatSeparators above={above} at={message.createdAt}>
                            {digest !== null && (
                                // No jump here: the reader is already standing on the boundary.
                                <TalkUnreadDigestCard
                                    digest={digest.digest}
                                    onMarkAllRead={row.handlers.markAllRead}
                                    marking={digest.marking}
                                    // Tinted, because here the card lies on the panel's own surface: at bg-card it would be a box
                                    // drawn on its own colour, with only a hairline to find it by.
                                    className="mt-2 bg-muted/40"
                                />
                            )}
                        </ChatSeparators>
                        <TalkRow
                            {...row}
                            message={message}
                            saved={savedHere.get(message.id) ?? message.saved}
                            chips={chipsWithPending(message.reactions ?? NO_CHIPS, pendingReactions, message.id)}
                            keepLabel={message.isOwn ? ownKeepLabel : keepLabel}
                            chosen={choosing === null ? null : choosing.has(message.id)}
                            highlighted={message.id === highlightId}
                            grouped={foldsInto(previous, message, restartsHere)}
                            separatorAbove={restartsHere}
                        />
                    </Fragment>
                );
            })}
        </ChatPart>
    );
});
