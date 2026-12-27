import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowUp } from 'lucide-react';
import { Fragment, memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChatArrivals } from '@/components/chat-arrivals';
import { ChatJumpToLatest } from '@/components/chat-jump-to-latest';
import { ChatSeparators } from '@/components/chat-separators';
import { ChatScrollDay } from '@/components/chat-scroll-day';
import { EditBodyDialog } from '@/components/compose/edit-body-dialog';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { chipsWithPending, isPending, noPending, withoutPending, withPending, type PendingReactions, type ReactionOp } from '@/lib/reactions/overlay';
import { foldsInto } from '@/lib/chat/message-grouping';
import { raiseHttpFailure } from '@/lib/http-exception';
import { separatorsAbove } from '@/lib/chat/separators';
import { digestPlacement, dividerBeforeId, readThroughBoundary } from '@/lib/chat/unread';
import { atFoot, useChatPosition } from '@/lib/chat/use-chat-position';
import { newSendKey, SendFailed, useChatStream } from '@/lib/chat/use-chat-stream';
import { ask, keepingMember, onOffline } from '@/lib/offline/device';
import { sendByOutbox, useOnline, useOutbox } from '@/lib/offline/outbox';
import { OfflineLine } from '@/components/offline/offline-notice';
import { WaitingMessage } from '@/components/offline/waiting-message';
import { useScrollDay } from '@/lib/chat/use-scroll-day';
import { useMarkRead } from '@/lib/chat/use-mark-read';
import type { LiveTicket } from '@/lib/live';
import { jumpToUnreadPhrase } from '@/lib/count-phrase';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { postEdit, postJson } from '@/lib/post-edit';
import { requestUnreadRefresh } from '@/lib/unread-refresh';
import type { CommunitySummary } from '@/pages/community/types';
import type { MentionPayloadRow } from '@/lib/mention-draft';
import { PostHere } from '@/lib/polls/post-here';
import type { PollDraft } from '@/lib/polls/types';
import { appendPoll } from '@/lib/polls/votes';
import type { OfferedStickers } from '@/lib/stickers/layout';
import type { PageProps } from '@/types';
import { MembersOnlyNotice } from '@/pages/group/members-only-notice';
import { EntryDialog } from '@/pages/group/calendar/entry-dialog';
import { draftFrom } from '@/pages/group/calendar/from-message';
import { useWhen } from '@/pages/group/calendar/when';
import { TalkComposer } from './composer';
import { ChooseBar } from './keep/choose-bar';
import { asOfNow, hand, HttpFailed, keepable, keepFor, letGo } from './keep/kept';
import { TalkMessageRow } from './message-row';
import { OpenDayButton } from './open-day';
import { TalkMessageSheet } from './message-sheet';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { FirstUseHint } from '@/components/row/first-use-hint';
import { SelectTextSheet } from '@/components/row/select-text-sheet';
import { useRowSheet } from '@/components/row/use-row-sheet';
import { useRowActionsHint } from '@/lib/use-row-actions-hint';
import { TalkUnreadDigestCard } from './unread-digest';
import type { ChatReactionChip } from '@/lib/chat/types';
import type { TalkMessage, TalkPage, TalkUnreadDigest, TalkUnreadSnapshot } from './types';
import type { ReactionOption } from '@/lib/reactions/types';

interface TalkProps extends PageProps {
    group: CommunitySummary;
    page: TalkPage;
    /** The message a `?m=` link, or the `day` of a `?day=` one, opened on; `page` is the slice it sits in. */
    anchor: { messageId: number; day: string | null } | null;
    canPost: boolean;
    canAddToCalendar: boolean;
    canPostTopic: boolean;
    membersOnly: boolean;
    isMember: boolean;
    joinPending: boolean;
    talkUnreadSnapshot: TalkUnreadSnapshot | null;
    /** Absent — not null — unless the backlog is large enough to be worth a catch-up card. */
    unreadDigest?: TalkUnreadDigest;
    /**
     * Where the poll starts reading changes to messages already sent from: reactions, edits, and link cards that arrived later
     * (docs/internals/group-talk.md, "The version is the second watermark").
     */
    reactionsVersion: number;
    /** Lets the page hear at once of something new; null on a site without a hub (lib/live.ts). */
    live: LiveTicket | null;
    /** The one set the site offers (docs/internals/reactions.md, "The vocabulary"). */
    reactionVocabulary: ReactionOption[];
    /** What a sticker may be made of; null while the site has them switched off. */
    stickers: OfferedStickers | null;
}

const mentionFields = (mentions: MentionPayloadRow[]): [string, string][] =>
    mentions.flatMap((mention, index): [string, string][] => [
        [`mentions[${index}][member_id]`, String(mention.member_id)],
        [`mentions[${index}][offset]`, String(mention.offset)],
        [`mentions[${index}][length]`, String(mention.length)],
    ]);

const NO_CHIPS: ChatReactionChip[] = [];

interface RowHandlers {
    edit: (message: TalkMessage) => void;
    remove: (id: number) => void;
    openActions: (id: number, row: HTMLElement) => void;
    reply: (message: TalkMessage) => void;
    addToCalendar: (message: TalkMessage) => void;
    keep: (message: TalkMessage) => void;
    jumpToReply: (parent: { id: number; cursor: string }) => void;
    toggleReaction: (id: number, emoji: string, mine: boolean) => void;
    showReactors: (id: number, emoji?: string) => void;
}

/** Skipped by a page render only while every prop keeps its identity, so none may be built inline. */
const TalkRow = memo(function TalkRow({
    message,
    chips,
    vocabulary,
    canPost,
    canAddToCalendar,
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
    chips: ChatReactionChip[];
    vocabulary: ReactionOption[];
    canPost: boolean;
    canAddToCalendar: boolean;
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
    const addable = canAddToCalendar && message.calendarEntry === null && message.body.trim() !== '';
    const read = addable ? draftFrom(message.body, date.siteDay(message.createdAt) ?? today, today) : null;

    return (
        <TalkMessageRow
            message={message}
            groupId={groupId}
            calendar={read === null ? null : { when: read.offered ? when.whole(read.draft) : null, onAdd: () => handlers.addToCalendar(message) }}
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

/** A burst of messages is kept once. */
const KEEP_AFTER_MS = 1000;

/** What of the page is the talk's own, for the device to keep; the frame's comes from the home. */
function roomProps({ group, canPost, canAddToCalendar, canPostTopic, membersOnly, isMember, joinPending, notifyLevel, newMessagesNotified, reactionVocabulary, stickers, openSections }: TalkProps) {
    // The unread line has been seen, and a ticket for the hub lasts minutes.
    return { group, canPost, canAddToCalendar, canPostTopic, membersOnly, isMember, joinPending, notifyLevel, newMessagesNotified, reactionVocabulary, stickers, openSections, anchor: null, talkUnreadSnapshot: null, live: null };
}

export default function GroupTalkIndex() {
    const t = useT();
    const date = useDateFormat();
    const confirm = useConfirm();
    const allProps = usePage<TalkProps>().props;
    const { group, page, anchor, canPost, canAddToCalendar, canPostTopic, membersOnly, isMember, joinPending, talkUnreadSnapshot, unreadDigest, reactionsVersion, live, reactionVocabulary, stickers, enabledFeatures, auth, keptAt } =
        allProps;
    const online = useOnline();
    const outboxItems = useOutbox();
    const waiting = outboxItems.filter((item) => item.groupId === group.id);
    // The member's id where talk is kept on this device, which is the worker's to know until the page has settled.
    const keeper = isMember && enabledFeatures.offline && keepingMember() === auth.user?.id ? (auth.user?.id ?? null) : null;
    // Memoized because the stream's poll and reads hang off their identity: a fresh object each render
    // would tear the interval down and start it again.
    const endpoints = useMemo(
        () => ({
            messages: (query: string) => `/groups/${group.id}/talk/messages${query}`,
            send: `/groups/${group.id}/talk`,
            sendsOnce: true,
            delete: (id: number) => `/groups/${group.id}/talk/messages/${id}/delete`,
        }),
        [group.id],
    );
    const reactionEndpoints = useMemo(
        () => ({
            initialVersion: reactionsVersion,
            add: (id: number) => `/groups/${group.id}/talk/messages/${id}/reactions`,
            remove: (id: number) => `/groups/${group.id}/talk/messages/${id}/reactions/delete`,
        }),
        [group.id, reactionsVersion],
    );
    const stream = useChatStream(endpoints, page, reactionEndpoints, live, keptAt !== undefined);
    const messages = stream.messages;
    const streamSend = stream.send;
    const generation = stream.generation;
    const position = useChatPosition(stream, 'data-talk-message-id', anchor?.messageId ?? null);
    const { atLatest, atBottom, arrivals, highlightId, landOn } = position;

    // Reported only from the foot of the live window (docs/internals/group-talk.md, "Mark-read is
    // client-named, server-resolved, and monotonic").
    useMarkRead(`/groups/${group.id}/talk/read`, messages[messages.length - 1]?.id, isMember && position.atEnd, stream.isLive);

    // The line and the banner below come off the render-time snapshot, which only the reload after a
    // history restore rewrites (docs/internals/group-talk.md, "The divider is a snapshot, and the
    // banner is what it cannot draw").
    const dividerId = dividerBeforeId(messages, readThroughBoundary(talkUnreadSnapshot), stream.hasOlder);
    const backlog = dividerId === null && talkUnreadSnapshot !== null && talkUnreadSnapshot.count > 0 ? talkUnreadSnapshot : null;

    // The catch-up is one offer from both placements, and spending it is what withdraws it
    // (docs/internals/group-talk.md, "The absence digest").
    const [caughtUp, setCaughtUp] = useState(false);
    const [catchingUp, setCatchingUp] = useState(false);
    const digestAt = digestPlacement(unreadDigest !== undefined, dividerId, backlog !== null, caughtUp);

    // Where the reading area begins, handed to the hook so the offset stays in the class that sets it.
    const scrollDayLine = useRef<HTMLDivElement>(null);
    const scrollDay = useScrollDay('[data-talk-message-id]', scrollDayLine, backlog !== null, () => atFoot() && atLatest);
    const scrollDayAt = scrollDay.index === null ? null : (messages[scrollDay.index]?.createdAt ?? null);

    // `press` tells one press on Reply from the next, on the same message too.
    const [replyTo, setReplyTo] = useState<{ message: TalkMessage; press: number } | null>(null);
    const stageReply = (message: TalkMessage) => setReplyTo((current) => ({ message, press: (current?.press ?? 0) + 1 }));
    // Its author may edit the message while the answer to it is being written. Kept as last seen once it leaves the page.
    const replyToNow = replyTo === null ? undefined : messages.find((message) => message.id === replyTo.message.id);
    if (replyTo !== null && replyToNow !== undefined && replyToNow !== replyTo.message) {
        setReplyTo({ ...replyTo, message: replyToNow });
    }

    // The day last asked for and where it opened, for a day on which nothing was said.
    const [openedDay, setOpenedDay] = useState(() => (anchor?.day == null ? null : { day: anchor.day, id: anchor.messageId }));
    const openDay = async (day: string) => {
        const id = await position.jumpToDay(day);
        if (id !== null) {
            setOpenedDay({ day, id });
        }

        return id !== null;
    };
    const silentDay = (at: number): string | null => {
        if (openedDay === null || openedDay.id !== messages[at]!.id || days[at] === openedDay.day) {
            return null;
        }
        const day = date.civilDate(openedDay.day, true);
        if (days[at]! > openedDay.day) {
            return t('Nothing was said on :day. This is what came next.', { day });
        }

        // Until something newer comes.
        return atLatest && at === messages.length - 1 ? t('Nothing was said on :day or since. This is the newest message.', { day }) : null;
    };

    const jumpToReply = (parent: { id: number; cursor: string }) => {
        if (!position.jumpToRow(parent.id)) {
            position.jumpToContext(parent.cursor, parent.id);
        }
    };

    const send = async (body: string, mentions: MentionPayloadRow[], images: File[], sticker?: string, poll?: PollDraft) => {
        const parent = replyTo;
        const fields: [string, string][] = [
            ...mentionFields(mentions),
            ...(sticker === undefined ? [] : ([['sticker', sticker]] as [string, string][])),
            // Only when answering something — a present-but-empty reply_to_message_id 422s by design.
            ...(parent === null ? [] : ([['reply_to_message_id', String(parent.message.id)]] as [string, string][])),
        ];
        const key = keeper === null ? null : newSendKey();
        // A poll is made on the site: it is never kept waiting.
        const outcome =
            keeper === null || key === null || poll !== undefined
                ? null
                : await sendByOutbox({
                      key,
                      memberId: keeper,
                      groupId: group.id,
                      groupName: group.name,
                      body,
                      fields,
                      images,
                      replyTo: parent === null ? null : { name: parent.message.author?.name ?? null, excerpt: parent.message.body.slice(0, 100) },
                  });
        if (outcome?.type === 'refused') {
            throw new SendFailed(outcome.errors, outcome.status);
        }
        if (outcome?.type === 'waiting' || (outcome?.type === 'sent' && outcome.message === null)) {
            if (atLatest) {
                position.jumpToLatest();
            }
        } else if (outcome !== null) {
            landOn(await stream.take(outcome.message as TalkMessage));
        } else {
            const id = await streamSend(body, images, (form) => {
                fields.forEach(([name, value]) => form.append(name, value));
                if (poll !== undefined) {
                    appendPoll(form, poll);
                } else if (key !== null) {
                    // The outbox may hold it after all, and send it once more.
                    form.append('send_key', key);
                }
            });
            landOn(id);
        }
        // Reached only when the write lands, and cleared only if it is still the reply just sent: a
        // refusal leaves the staged reply standing, and one staged mid-flight survives.
        setReplyTo((current) => (current?.message.id === parent?.message.id && current?.press === parent?.press ? null : current));
    };

    // Stable, since every poll in the list hears of a change to it. Never in answer to the staged message.
    const postHere = useCallback(
        async (body: string) => landOn(await streamSend(body, [])),
        [streamSend, landOn],
    );

    // No message id is this endpoint's "read through the latest", resolved server-side
    // (docs/internals/group-talk.md, "Mark-read is client-named, server-resolved, and monotonic").
    const markAllRead = async () => {
        if (catchingUp) {
            return;
        }

        setCatchingUp(true);
        try {
            const response = await fetch(`/groups/${group.id}/talk/read`, {
                method: 'POST',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json', Accept: 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({}),
            });

            if (response.ok) {
                setCaughtUp(true);
                requestUnreadRefresh();
            }
        } catch {
            // A network reject leaves the card as it stands: the reader can simply tap again.
        } finally {
            setCatchingUp(false);
        }
    };

    const remove = async (id: number, opener: HTMLElement | null = null) => {
        if (await confirm({ title: t('Delete this message?'), confirmLabel: t('Delete'), danger: true, opener })) {
            void stream.remove(id);
        }
    };

    const [editing, setEditing] = useState<{ message: TalkMessage; opener: HTMLElement | null } | null>(null);
    const startEdit = (message: TalkMessage, opener: HTMLElement | null = null) =>
        setEditing({ message, opener: opener ?? (document.activeElement instanceof HTMLElement ? document.activeElement : null) });

    // Which row has its picker open is the row's own state, not this page's.
    const [pendingReactions, setPendingReactions] = useState<PendingReactions>(noPending);
    const [reactorsFor, setReactorsFor] = useState<{ id: number; emoji?: string; opener?: HTMLElement | null } | null>(null);
    // Stable, because the dialog reads its list once per URL: a fresh closure every render would be
    // a fresh read every poll tick.
    const closeReactors = useCallback(() => setReactorsFor(null), []);

    const [arranging, setArranging] = useState<TalkMessage | null>(null);
    const canDiary = canPost && enabledFeatures.diary;
    const canKeep = canPostTopic || canDiary;
    const keepLabel = !canDiary ? t('Keep in a %topic%') : !canPostTopic ? t('Keep in a %diary%') : t('Keep in a %topic% or %diary%');
    // A diary takes only one's own.
    const keepLabelOf = (message: TalkMessage) => (canPostTopic || (canDiary && message.isOwn) ? keepLabel : null);
    // The messages being chosen to be kept; null while none are. Held whole, as the page may move on to another stretch of the talk. A
    // link from the form of a topic opens the talk with none yet.
    const [choosing, setChoosing] = useState<ReadonlyMap<number, TalkMessage> | null>(() => (canKeep && new URLSearchParams(window.location.search).has('keep') ? new Map() : null));
    const chosen = choosing === null ? [] : [...choosing.values()];
    const here = messages.filter((message) => choosing?.has(message.id));
    // Only within the stretch on the screen: what lies between two of them is not known here.
    const span = here.length < 2 ? here : messages.slice(messages.indexOf(here[0]!), messages.indexOf(here.at(-1)!) + 1).filter((message) => keepable(message) && keepLabelOf(message) !== null);
    const toggleChosen = (message: TalkMessage) =>
        setChoosing((current) => {
            const next = new Map(current);
            if (!next.delete(message.id)) {
                next.set(message.id, message);
            }

            return next;
        });
    const stopChoosing = () => {
        setChoosing(null);
        const url = new URL(window.location.href);
        if (url.searchParams.has('keep')) {
            url.searchParams.delete('keep');
            router.replace({ url: `${url.pathname}${url.search}${url.hash}`, preserveScroll: true, preserveState: true });
        }
    };
    const [making, setMaking] = useState(false);
    const [allGone, setAllGone] = useState(false);
    const isShown = useRef(true);
    useEffect(() => {
        isShown.current = true;

        return () => {
            isShown.current = false;
        };
    }, []);
    const keep = async (to: 'topic' | 'diary') => {
        setMaking(true);
        setAllGone(false);
        try {
            const wanted = chosen.filter((message) => to === 'topic' || message.isOwn).length;
            const now = (await asOfNow(group.id, chosen.map((message) => message.id))).filter(keepable);
            const taken = now.filter((message) => to === 'topic' || message.isOwn).length;
            // Left meanwhile for another page, which is not to be taken away.
            if (!isShown.current) {
                return;
            }
            if (taken === 0) {
                setChoosing(new Map(now.map((message) => [message.id, message])));
                setAllGone(true);

                return;
            }
            hand(keepFor(to, now, { id: group.id, membersOnly }, wanted - taken));
            let arrived = false;
            router.visit(to === 'topic' ? `/groups/${group.id}/topics/new` : '/diary/new', {
                onSuccess: (page) => {
                    arrived = page.component === (to === 'topic' ? 'group/topic/edit' : 'diary/new');
                },
                // The form never opened: what was said must not wait in memory for the next one.
                onFinish: () => arrived || letGo(),
            });
        } catch (error) {
            if (isShown.current) {
                raiseHttpFailure(error instanceof HttpFailed ? error.status : 0);
            }
        } finally {
            setMaking(false);
        }
    };
    const heardAt = stream.heardAt.current === null ? (keptAt ?? null) : new Date(stream.heardAt.current).toISOString();
    const today = date.siteDay(new Date().toISOString())!;
    const sheet = useRowSheet();
    const hint = useRowActionsHint();
    const sheetMessage = sheet.press === null ? undefined : messages.find((message) => message.id === sheet.press!.id);
    const sheetKeepLabel = sheetMessage === undefined ? null : keepLabelOf(sheetMessage);

    const toggleReaction = (messageId: number, emoji: string, mine: boolean) => {
        hint.dismiss();
        if (isPending(pendingReactions, messageId, emoji)) {
            return;
        }

        const op: ReactionOp = mine ? 'remove' : 'add';
        setPendingReactions((current) => withPending(current, messageId, emoji, op));
        // Settled the same way whichever it was: what the server said is already in the list, and a
        // refusal leaves the row as it stands rather than as it stood when the tap was made.
        const settle = () => setPendingReactions((current) => withoutPending(current, messageId, emoji));
        void stream.react(messageId, emoji, op).then(settle, settle);
    };

    const takeQuietly = stream.takeQuietly;
    useEffect(
        () =>
            onOffline((message) => {
                if (message.type === 'outbox-sent' && message.groupId === group.id) {
                    takeQuietly(message.message as TalkMessage | null);
                }
            }),
        [group.id, takeQuietly],
    );
    const toKeep = {
        ...roomProps(allProps),
        page: { messages, hasOlder: stream.hasOlder, hasNewer: false },
        reactionsVersion: stream.reactionsVersion ?? reactionsVersion,
    };
    const latestToKeep = useRef(toKeep);
    latestToKeep.current = toKeep;
    useEffect(() => {
        // Not what came from the device itself, before the site has answered.
        if (keeper === null || !atLatest || !stream.reached) {
            return;
        }
        const timer = setTimeout(() => void ask({ type: 'keep-room', memberId: keeper, props: latestToKeep.current }).catch(() => {}), KEEP_AFTER_MS);

        return () => clearTimeout(timer);
    }, [keeper, atLatest, messages, stream.reached]);

    const latest = useRef<RowHandlers>(null!);
    latest.current = {
        edit: (message) => startEdit(message),
        remove: (id) => void remove(id),
        openActions: (id, row) => {
            hint.dismiss();
            sheet.open(id, row);
        },
        reply: stageReply,
        addToCalendar: setArranging,
        keep: toggleChosen,
        jumpToReply,
        toggleReaction,
        showReactors: (id, emoji) => setReactorsFor({ id, emoji }),
    };
    // One object for the page's life, each call reading the handlers of the render it lands in: a
    // memoized row would otherwise keep the closures of the render it was last drawn by.
    const rowHandlers = useMemo<RowHandlers>(
        () => ({
            edit: (message) => latest.current.edit(message),
            remove: (id) => latest.current.remove(id),
            openActions: (id, row) => latest.current.openActions(id, row),
            reply: (message) => latest.current.reply(message),
            addToCalendar: (message) => latest.current.addToCalendar(message),
            keep: (message) => latest.current.keep(message),
            jumpToReply: (parent) => latest.current.jumpToReply(parent),
            toggleReaction: (id, emoji, mine) => latest.current.toggleReaction(id, emoji, mine),
            showReactors: (id, emoji) => latest.current.showReactors(id, emoji),
        }),
        [],
    );
    const days = messages.map((message) => date.siteDay(message.createdAt));

    return (
        <>
            <Head title={`${t('Talk')} - ${group.name}`} />

            <ChatArrivals messages={messages} live={atLatest && stream.caughtUp} generation={generation} />

            {/* Withheld while the banner has this slot, and at the foot of the live window
                (docs/internals/group-talk.md, "Date headings, and what stands above a row"). */}
            <ChatScrollDay ref={scrollDayLine} at={scrollDayAt} />

            {backlog !== null && (
                // Sticky, because the reader opens at the foot and the boundary this offers is a
                // page or more above them.
                <div className="sticky top-below-place-2 z-20 flex justify-center">
                    {digestAt === 'banner' && unreadDigest !== undefined ? (
                        <TalkUnreadDigestCard
                            digest={unreadDigest}
                            onMarkAllRead={markAllRead}
                            marking={catchingUp}
                            onJump={() => position.jumpToContext(backlog.cursor)}
                            className="w-full max-w-sm shadow-md"
                        />
                    ) : (
                        <Button size="sm" variant="secondary" elevated onClick={() => position.jumpToContext(backlog.cursor)}>
                            <ArrowUp className="size-4" aria-hidden />
                            {jumpToUnreadPhrase(t, backlog.count)}
                        </Button>
                    )}
                </div>
            )}

            {canPost && messages.length > 0 && <FirstUseHint visible={hint.visible && reactionVocabulary.length > 0} onDismiss={hint.dismiss} />}
            {/* The composer under this list is not a Card and imports the same edge constant, so the
                two cannot end on different lines (components/card.tsx). */}
            <PostHere value={canPost ? postHere : null}>
                <Panel flush variant="bleed" className="mb-0 lg:mb-4">
                    {(stream.hasOlder || openedDay !== null || !atLatest) && <OpenDayButton onOpen={openDay} />}
                    {stream.hasOlder && (
                        <Button variant="row" size="row" edge="bottom" loading={stream.loadingOlder} onClick={position.loadOlder}>
                            {t('Load older messages')}
                        </Button>
                    )}

                    {messages.length === 0 ? (
                        // Older rows may remain unloaded, and then the talk is not one nothing was said in.
                        !stream.hasOlder && (
                            <div className="space-y-2 px-4 py-4 text-sm sm:px-5">
                                <p className="text-muted-foreground">{t('Nothing has been said in this talk yet.')}</p>
                                <p>
                                    <Link href={`/groups/${group.id}`} className="text-link hover:underline">
                                        {t('Open the %community% page')}
                                    </Link>
                                </p>
                            </div>
                        )
                    ) : (
                        // Not the shared List: nothing rules between these rows
                        // (docs/internals/group-talk.md, "Date headings, and what stands above a row").
                        <ul className="pb-3">
                            {messages.map((message, index) => {
                                const previous = messages[index - 1];
                                const opensDay = previous === undefined || days[index] !== days[index - 1];
                                const above = separatorsAbove({ opensDay, isUnreadBoundary: message.id === dividerId });
                                // Whatever stands above the row holds its run open (message-grouping):
                                // the row says again who is speaking.
                                const silent = silentDay(index);
                                const restartsHere = above.length > 0 || silent !== null;

                                return (
                                <Fragment key={message.id}>
                                    {silent !== null && <li className="px-4 py-4 text-center text-sm text-muted-foreground sm:px-5">{silent}</li>}
                                    <ChatSeparators above={above} at={message.createdAt}>
                                        {digestAt === 'divider' && unreadDigest !== undefined && (
                                            // No jump here: the reader is already standing on the
                                            // boundary.
                                            <TalkUnreadDigestCard
                                                digest={unreadDigest}
                                                onMarkAllRead={markAllRead}
                                                marking={catchingUp}
                                                // Tinted, because here the card lies on the panel's
                                                // own surface: at bg-card it would be a box drawn on
                                                // its own colour, with only a hairline to find it by.
                                                className="mt-2 bg-muted/40"
                                            />
                                        )}
                                    </ChatSeparators>
                                    <TalkRow
                                        message={message}
                                        chips={chipsWithPending(message.reactions ?? NO_CHIPS, pendingReactions, message.id)}
                                        vocabulary={reactionVocabulary}
                                        canPost={canPost}
                                        canAddToCalendar={canAddToCalendar}
                                        keepLabel={keepLabelOf(message)}
                                        chosen={choosing === null ? null : choosing.has(message.id)}
                                        today={today}
                                        groupId={group.id}
                                        highlighted={message.id === highlightId}
                                        grouped={foldsInto(previous, message, restartsHere)}
                                        separatorAbove={restartsHere}
                                        handlers={rowHandlers}
                                    />
                                </Fragment>
                                );
                            })}
                        </ul>
                    )}

                    {atLatest && waiting.length > 0 && (
                        <ul aria-label={t('Messages not sent yet')} className="space-y-4 border-t border-dashed border-border py-3">
                            {waiting.map((item) => (
                                <li key={item.key} className="px-4 pl-16 sm:px-5 sm:pl-17">
                                    <WaitingMessage item={item} />
                                </li>
                            ))}
                        </ul>
                    )}
                    {!atLatest && (
                        <Button variant="row" size="row" edge="top" loading={stream.loadingNewer} onClick={() => void stream.loadNewer()}>
                            {t('Load newer messages')}
                        </Button>
                    )}
                    <div data-conversation-end />
                </Panel>
            </PostHere>

            {!atBottom && <ChatJumpToLatest arrivals={arrivals} onJump={position.jumpToLatest} className="bottom-composer-2" />}

            {reactorsFor !== null && (
                <ReactorsDialog url={`/groups/${group.id}/talk/messages/${reactorsFor.id}/reactions`} emoji={reactorsFor.emoji} returnFocusTo={reactorsFor.opener} onClose={closeReactors} />
            )}

            {sheetMessage !== undefined && (
                <TalkMessageSheet
                    message={sheetMessage}
                    chips={chipsWithPending(sheetMessage.reactions ?? [], pendingReactions, sheetMessage.id)}
                    vocabulary={reactionVocabulary}
                    canReact={canPost}
                    canReply={canPost}
                    onToggle={(emoji, mine) => toggleReaction(sheetMessage.id, emoji, mine)}
                    onShowReactors={(opener) => setReactorsFor({ id: sheetMessage.id, opener })}
                    onReply={() => stageReply(sheetMessage)}
                    onAddToCalendar={canAddToCalendar && sheetMessage.calendarEntry === null && sheetMessage.body.trim() !== '' ? () => setArranging(sheetMessage) : undefined}
                    keep={sheetKeepLabel === null || !keepable(sheetMessage) ? undefined : { label: sheetKeepLabel, onKeep: () => toggleChosen(sheetMessage) }}
                    onEdit={(opener) => startEdit(sheetMessage, opener)}
                    onDelete={(opener) => void remove(sheetMessage.id, opener)}
                    returnFocusTo={sheet.press?.row ?? null}
                    onSelectText={sheet.selectText}
                    onClose={sheet.close}
                />
            )}
            {sheet.selecting !== null && <SelectTextSheet text={sheet.selecting.text} returnFocusTo={sheet.selecting.row} onClose={sheet.closeSelect} />}

            {editing !== null && (
                <EditBodyDialog
                    key={editing.message.id}
                    title={t('Edit message')}
                    body={editing.message.body}
                    mentions={editing.message.mentions}
                    canBeEmpty={editing.message.images.length > 0 || editing.message.files.length > 0}
                    candidatesUrl={`/groups/${group.id}/talk/mention-candidates`}
                    onSave={async (body, mentions) => {
                        const answer = await postEdit<{ message: TalkMessage; version: number }>(
                            `/groups/${group.id}/talk/messages/${editing.message.id}/edit`,
                            body,
                            mentions,
                        );
                        stream.edited(answer.message, answer.version);
                    }}
                    opener={editing.opener}
                    onClose={() => setEditing(null)}
                />
            )}

            {canAddToCalendar && (
                <EntryDialog
                    shown={
                        arranging === null
                            ? null
                            : {
                                  kind: 'message',
                                  groupId: group.id,
                                  draft: draftFrom(arranging.body, date.siteDay(arranging.createdAt) ?? today, today).draft,
                                  quote: arranging.body,
                                  onSave: async (sent) => {
                                      const answer = await postJson<{ message: TalkMessage; version: number }>(`/groups/${group.id}/talk/messages/${arranging.id}/calendar`, sent);
                                      stream.edited(answer.message, answer.version);
                                  },
                              }
                    }
                    groupName={() => group.name}
                    canWrite={() => true}
                    onClose={() => setArranging(null)}
                />
            )}

            {choosing !== null && (
                <ChooseBar
                    count={chosen.length}
                    between={span.length - here.length}
                    ownCount={chosen.filter((message) => message.isOwn).length}
                    canTopic={canPostTopic}
                    canDiary={canDiary}
                    onBetween={() => setChoosing(new Map([...chosen, ...span].map((message) => [message.id, message])))}
                    making={making}
                    allGone={allGone}
                    onKeep={(to) => void keep(to)}
                    onCancel={stopChoosing}
                />
            )}
            {canPost ? (
                // Kept while messages are chosen, with what is written in it.
                <div className={choosing === null ? 'contents' : 'hidden'}>
                    <TalkComposer groupId={group.id} replyTo={replyTo?.message ?? null} replyPress={replyTo?.press} onCancelReply={() => setReplyTo(null)} stickers={stickers} takesPoll={enabledFeatures.polls} notice={keeper !== null && (!online || !stream.reached) && <OfflineLine at={heardAt} />} onSend={send} onStartOver={stream.startOver} />
                </div>
            ) : (
                // With no composer standing on the screen's foot, this takes back both the padding the
                // frame gives it and the home-indicator strip.
                <div className="max-lg:pb-offset-8">
                    <MembersOnlyNotice groupId={group.id} joinPending={joinPending} message={t('To post, join this %community% first.')} />
                </div>
            )}
        </>
    );
}
