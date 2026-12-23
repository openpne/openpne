import { useRef } from 'react';
import { ChatComposer } from '@/components/compose/chat-composer';
import { Textarea } from '@/components/ui/textarea';
import { useAutoGrow } from '@/lib/auto-grow';
import { useT } from '@/lib/i18n';

/** A direct message carries no mentions, so this is a plain field rather than talk's MentionTextarea. */
function MessageField({ counterpartName, body, onChange }: { counterpartName: string; body: string; onChange: (body: string) => void }) {
    const t = useT();
    const field = useRef<HTMLTextAreaElement>(null);
    useAutoGrow(field, body);

    return (
        <Textarea
            ref={field}
            aria-label={t('Message')}
            placeholder={t('Message :name', { name: counterpartName })}
            rows={1}
            value={body}
            onChange={(event) => onChange(event.target.value)}
            variant="chat"
            className="max-h-40 min-h-11 resize-none overflow-y-auto"
        />
    );
}

export function ConversationComposer({ counterpartName, onSend }: { counterpartName: string; onSend: (body: string, images: File[]) => Promise<void> }) {
    return <ChatComposer onSend={onSend} field={(body, setBody) => <MessageField counterpartName={counterpartName} body={body} onChange={setBody} />} />;
}
