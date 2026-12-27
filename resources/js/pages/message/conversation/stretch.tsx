import { Fragment, memo } from 'react';
import { ChatPart } from '@/components/chat-list';
import { ChatSeparators } from '@/components/chat-separators';
import { foldsInto } from '@/lib/chat/message-grouping';
import { separatorsAbove } from '@/lib/chat/separators';
import type { Stretch } from '@/lib/chat/stretches';
import { useDateFormat } from '@/lib/use-date-format';
import { ConversationMessageRow } from './message-row';
import type { ConversationMessage } from './types';

/** Part of the list (lib/chat/stretches.ts), drawn again only when something in it changes. */
export const ConversationStretch = memo(function ConversationStretch({
    stretch,
    last,
    dividerId,
    highlightId,
}: {
    stretch: Stretch<ConversationMessage>;
    /** Whether it ends the list. */
    last: boolean;
    /** The message under the unread line, when it is here. */
    dividerId: number | null;
    highlightId: number | null;
}) {
    const date = useDateFormat();

    return (
        <ChatPart of={stretch} last={last}>
            {stretch.messages.map((message, index) => {
                const previous = index === 0 ? stretch.before : stretch.messages[index - 1];
                const opensDay = previous === undefined || date.siteDay(message.createdAt) !== date.siteDay(previous.createdAt);
                const above = separatorsAbove({ opensDay, isUnreadBoundary: message.id === dividerId });
                const restartsHere = above.length > 0;
        
                return (
                    <Fragment key={message.id}>
                        <ChatSeparators above={above} at={message.createdAt} />
                        <ConversationMessageRow
                            message={message}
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
