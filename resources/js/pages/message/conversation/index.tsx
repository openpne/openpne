import { Head, usePage } from '@inertiajs/react';
import { ArrowUp } from 'lucide-react';
import { Fragment, useMemo, useRef } from 'react';
import { ChatArrivals } from '@/components/chat-arrivals';
import { ChatJumpToLatest } from '@/components/chat-jump-to-latest';
import { ChatSeparators } from '@/components/chat-separators';
import { ChatScrollDay } from '@/components/chat-scroll-day';
import { OfflineLine } from '@/components/offline/offline-notice';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { foldsInto } from '@/lib/chat/message-grouping';
import { atFoot, useChatPosition } from '@/lib/chat/use-chat-position';
import { useChatStream } from '@/lib/chat/use-chat-stream';
import { useScrollDay } from '@/lib/chat/use-scroll-day';
import { useMarkRead } from '@/lib/chat/use-mark-read';
import type { LiveTicket } from '@/lib/live';
import { separatorsAbove } from '@/lib/chat/separators';
import { dividerBeforeId, firstUnreadBoundary } from '@/lib/chat/unread';
import { jumpToUnreadPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { OfferedStickers } from '@/lib/stickers/layout';
import type { PageProps } from '@/types';
import type { MessageMember } from '../types';
import { ConversationComposer } from './composer';
import { DeleteConversation } from './delete-conversation';
import { ConversationMessageRow } from './message-row';
import type { ConversationPage, ConversationUnreadSnapshot } from './types';

interface ConversationProps extends PageProps {
    /** Who the conversation is with; null is the bucket every withdrawn member's messages fall into. */
    counterpart: MessageMember | null;
    page: ConversationPage;
    /** The message a `?m=` link opened on; `page` is the slice it sits in. */
    anchor: number | null;
    unreadSnapshot: ConversationUnreadSnapshot | null;
    /** Whether this conversation may be written to; false makes it read-only, not merely composer-less. */
    canSend: boolean;
    /** What a sticker may be made of; null while the site has them switched off. */
    stickers: OfferedStickers | null;
    /** Lets the page hear at once of something new; null on a site without a hub (lib/live.ts). */
    live: LiveTicket | null;
}

export default function MessageConversation() {
    const t = useT();
    const date = useDateFormat();
    const { counterpart, page, anchor, unreadSnapshot, canSend, stickers, live, keptAt } = usePage<ConversationProps>().props;
    // A departed member leaves no id to key a conversation by, so every one of them is addressed by
    // the bucket's own literal.
    const path = `/messages/${counterpart?.id ?? 'withdrawn'}`;
    // Memoized because the stream's poll and reads hang off their identity: a fresh object each render
    // would tear the interval down and start it again.
    const endpoints = useMemo(
        () => ({ messages: (query: string) => `${path}/messages${query}`, send: canSend ? path : undefined }),
        [path, canSend],
    );
    const stream = useChatStream(endpoints, page, undefined, live, keptAt !== undefined);
    const messages = stream.messages;
    const streamSend = stream.send;
    const generation = stream.generation;
    const position = useChatPosition(stream, 'data-conversation-message-id', anchor);
    const { atLatest, atBottom, arrivals, highlightId } = position;

    // Reported only from the foot of the live window (docs/internals/direct-messages.md, "Mark-read").
    useMarkRead(`${path}/read`, messages[messages.length - 1]?.id, position.atEnd, stream.isLive);

    // The line and the banner below come off the render-time snapshot, which only the reload after a
    // history restore rewrites (docs/internals/direct-messages.md, "Unread").
    const dividerId = dividerBeforeId(messages, firstUnreadBoundary(unreadSnapshot), stream.hasOlder);
    const backlog = dividerId === null && unreadSnapshot !== null ? unreadSnapshot : null;
    // Where the reading area begins, handed to the hook so the offset stays in the class that sets it.
    const scrollDayLine = useRef<HTMLDivElement>(null);
    const scrollDay = useScrollDay('[data-conversation-message-id]', scrollDayLine, backlog !== null, () => atFoot() && atLatest);
    const scrollDayAt = scrollDay.index === null ? null : (messages[scrollDay.index]?.createdAt ?? null);

    const send = async (body: string, images: File[], sticker?: string) => {
        const id = await streamSend(body, images, (form) => {
            if (sticker !== undefined) {
                form.append('sticker', sticker);
            }
        });
        position.landOn(id);
    };

    const notice = keptAt !== undefined && !stream.reached && <OfflineLine at={keptAt} sendsLater={false} />;
    // Built once so the list's bottom rhythm and the pill's offset answer to the same fact: whether
    // the page ends on a bar or on its own last row.
    const composer = counterpart !== null && canSend ? <ConversationComposer stickers={stickers} notice={notice} onSend={send} /> : null;

    return (
        <>
            <Head title={counterpart?.name ?? t('%Withdrawn_member%')} />

            {/* The withdrawn bucket keeps it: nobody can write there again, so it is the one
                conversation whose only remaining action is clearing it out. */}
            <DeleteConversation path={path} />

            <ChatArrivals messages={messages} live={atLatest && stream.caughtUp} generation={generation} />

            {/* Withheld while the banner has this slot, and at the foot of the live window
                (docs/internals/group-talk.md, "Date headings, and what stands above a row"). */}
            <ChatScrollDay ref={scrollDayLine} at={scrollDayAt} />

            {backlog !== null && (
                // Sticky, because the reader opens at the foot and the boundary this offers is a
                // page or more above them.
                <div className="sticky top-below-place-2 z-20 flex justify-center">
                    <Button size="sm" variant="secondary" elevated onClick={() => position.jumpToContext(backlog.cursor)}>
                        <ArrowUp className="size-4" aria-hidden />
                        {jumpToUnreadPhrase(t, backlog.count)}
                    </Button>
                </div>
            )}

            {/* With no composer standing on the page's foot, the list takes back both that rhythm and
                the home-indicator strip the shell leaves the composer, rather than ending the page on
                the screen's edge. */}
            {/* The composer under this list is not a Card and imports the same edge constant, so the
                two cannot end on different lines (components/card.tsx). */}
            {/* `mb-0` and the composer-less `max-lg:mb-offset-8` tie on specificity, so the conditional
                wins only because Tailwind emits variants after the base. */}
            <Panel
                flush
                variant="bleed"
                className={cn('mb-0 lg:mb-4', composer === null && 'max-lg:mb-offset-8')}
            >
                {stream.hasOlder && (
                    <Button variant="row" size="row" edge="bottom" loading={stream.loadingOlder} onClick={position.loadOlder}>
                        {t('Load older messages')}
                    </Button>
                )}

                {messages.length === 0 ? (
                    <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No messages yet.')}</p>
                ) : (
                    // Not the shared List: nothing rules between these rows
                    // (docs/internals/group-talk.md, "Date headings, and what stands above a row").
                    <ul className="pb-3">
                        {messages.map((message, index) => {
                            const previous = messages[index - 1];
                            const opensDay =
                                previous === undefined || date.siteDay(message.createdAt) !== date.siteDay(previous.createdAt);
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
                    </ul>
                )}

                {!atLatest && (
                    <Button variant="row" size="row" edge="top" loading={stream.loadingNewer} onClick={() => void stream.loadNewer()}>
                        {t('Load newer messages')}
                    </Button>
                )}
                <div data-conversation-end />
            </Panel>

            {!atBottom && <ChatJumpToLatest arrivals={arrivals} onJump={position.jumpToLatest} className={composer === null ? 'bottom-offset-4' : 'bottom-composer-2'} />}

            {composer}
        </>
    );
}
