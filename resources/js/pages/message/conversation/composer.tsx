import { useRef } from 'react';
import { ChatComposer } from '@/components/compose/chat-composer';
import { Textarea } from '@/components/ui/textarea';
import { useAutoGrow } from '@/lib/auto-grow';
import { useT } from '@/lib/i18n';
import type { OfferedStickers } from '@/lib/stickers/layout';

/** A direct message carries no mentions, so this is a plain field rather than talk's MentionTextarea. */
function MessageField({ body, onChange }: { body: string; onChange: (body: string) => void }) {
    const t = useT();
    const field = useRef<HTMLTextAreaElement>(null);
    useAutoGrow(field, body);

    return (
        <Textarea
            ref={field}
            aria-label={t('Message')}
            placeholder={t('Message')}
            rows={1}
            value={body}
            onChange={(event) => onChange(event.target.value)}
            variant="chat"
            className="max-h-40 min-h-11 resize-none overflow-y-auto"
        />
    );
}

export function ConversationComposer({
    stickers = null,
    onSend,
    onStartOver,
}: {
    /** Null while the site has stickers switched off. */
    stickers?: OfferedStickers | null;
    /** `sticker` is the look the body is sent in; without one it is ordinary words. */
    onSend: (body: string, images: File[], sticker?: string) => Promise<void>;
    onStartOver?: (from: 'field' | 'stickers') => void;
}) {
    return (
        <ChatComposer
            onSend={onSend}
            onSendOffered={(words, sticker) => onSend(words, [], sticker)}
            stickers={stickers}
            onStartOver={onStartOver}
            field={(body, setBody) => <MessageField body={body} onChange={setBody} />}
        />
    );
}
