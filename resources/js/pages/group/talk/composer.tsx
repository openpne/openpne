import { router, usePage } from '@inertiajs/react';
import { Reply, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { ChatComposer } from '@/components/compose/chat-composer';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { quotedBody } from '@/lib/quote';
import { type DraftMention, toPayload, type MentionPayloadRow } from '@/lib/mention-draft';
import type { PollDraft } from '@/lib/polls/types';
import type { OfferedStickers } from '@/lib/stickers/layout';
import type { TalkMessage } from './types';

function replyPreview(message: TalkMessage, imageLabel: string, fileLabel: string): string {
    const body = message.body.trim();

    return body !== '' ? body : message.images.length > 0 ? imageLabel : message.files.length > 0 ? fileLabel : '';
}

function ReplyStrip({ replyTo, press, onCancel }: { replyTo: TalkMessage; press?: number; onCancel: () => void }) {
    const t = useT();
    const strip = useRef<HTMLDivElement>(null);

    // MentionTextarea keeps its textarea ref private, so the composer's form is the handle that
    // reaches the caret. An edit or a reaction arriving for the message is no press on Reply, and must not take the focus.
    useEffect(() => {
        strip.current?.closest('form')?.querySelector('textarea')?.focus();
    }, [replyTo.id, press]);

    const replyName = replyTo.author?.name ?? t('%Withdrawn_member%');
    const replyLine = replyPreview(replyTo, t('Image'), t('File'));

    return (
        <div ref={strip} className="mb-2 flex items-center gap-2 rounded-lg border border-border bg-muted/40 py-1.5 pr-1.5 pl-3 text-sm">
            <Reply className="size-4 shrink-0 text-muted-foreground" aria-hidden />
            {/* The excerpt gives way before the name does, and both before the button that cancels. */}
            <span className="min-w-0 truncate">{t('Replying to :name', { name: replyName })}</span>
            <AiChip isAi={replyTo.author?.isAi ?? false} />
            {replyLine !== '' && <span className="min-w-0 shrink-[999] truncate text-muted-foreground">{replyLine}</span>}
            <Tip label={t('Cancel reply')}>
                <button
                    type="button"
                    onClick={onCancel}
                    className="ml-auto shrink-0 rounded p-1 text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                    <X className="size-4" aria-hidden />
                </button>
            </Tip>
        </div>
    );
}

/**
 * `replyTo` is the page's, and so is clearing it on a successful send, since the reply id rides that
 * send. A refused reply id stays staged for the member to resend or take back.
 */
export function TalkComposer({
    groupId,
    replyTo,
    replyPress,
    replyAwaited = null,
    onCancelReply,
    onReplyBack,
    stickers = null,
    takesPoll = false,
    onSend,
    onStartOver,
}: {
    groupId: number;
    replyTo: TalkMessage | null;
    /** Changes with every press on Reply, which brings the caret to the field. */
    replyPress?: number;
    /** The message answered while it is not here yet, to be kept with the writing. */
    replyAwaited?: number | null;
    onCancelReply: () => void;
    /** The unfinished writing that came back was an answer to this message. */
    onReplyBack?: (id: number) => void;
    /** Null while the site has stickers switched off. */
    stickers?: OfferedStickers | null;
    takesPoll?: boolean;
    /** `sticker` is the look the body is sent in; without one it is ordinary words. */
    onSend: (body: string, mentions: MentionPayloadRow[], images: File[], sticker?: string, poll?: PollDraft) => Promise<void>;
    onStartOver?: (from: 'field' | 'stickers') => void;
}) {
    const t = useT();
    const [quoted] = useState(quotedBody(usePage().url).replace(/^\n\n/, '\n'));
    // Out of the address once taken in, so that a reload after sending does not begin it again.
    useEffect(() => {
        if (quoted !== '') {
            router.replace({ url: window.location.pathname, preserveScroll: true, preserveState: true });
        }
    }, [quoted]);
    const [mentions, setMentions] = useState<DraftMention[]>([]);

    // The mentions leave and come back with the text they stand in (see ChatComposer).
    const sent = useRef<DraftMention[]>([]);
    const take = () => {
        sent.current = mentions;
        setMentions([]);
    };
    // Converted at submit, over the value actually being sent: the draft positions a mention
    // by UTF-16 offset, and the server measures code points.
    const send = (body: string, images: File[], ...as: [sticker?: string, poll?: PollDraft]) => onSend(body, toPayload(sent.current, body), images, ...as);
    const beside = useMemo(() => ({ mentions, replyTo: replyTo?.id ?? replyAwaited }), [mentions, replyTo?.id, replyAwaited]);
    const putBack = (offset: number) => setMentions((since) => [...sent.current, ...since.map((mention) => ({ ...mention, start: mention.start + offset }))]);

    return (
        <ChatComposer
            initialBody={quoted}
            beside={beside}
            onBeside={(kept) => {
                const { mentions: named = [], replyTo: answered = null } = kept as Partial<typeof beside>;
                setMentions(named);
                if (answered !== null) {
                    onReplyBack?.(answered);
                }
            }}
            onSend={send}
            onTake={take}
            onSendOffered={(words, sticker) => onSend(words, [], [], sticker)}
            stickers={stickers}
            takesPoll={takesPoll}
            onPutBack={putBack}
            onStartOver={onStartOver}
            above={replyTo !== null && <ReplyStrip replyTo={replyTo} press={replyPress} onCancel={onCancelReply} />}
            field={(body, setBody) => (
                <MentionTextarea
                    aria-label={t('Message')}
                    placeholder={t('Message')}
                    rows={1}
                    autoGrow
                    // The bar stands at the foot of the screen, with nothing under it to open into.
                    popup="above"
                    value={body}
                    onChange={setBody}
                    mentions={mentions}
                    onMentionsChange={setMentions}
                    // The room is the mentionable set, so the endpoint is the room's own.
                    candidatesUrl={`/groups/${groupId}/talk/mention-candidates`}
                    variant="chat"
                    className="max-h-40 min-h-11 resize-none overflow-y-auto"
                />
            )}
        />
    );
}
