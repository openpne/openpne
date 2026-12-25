import { usePage } from '@inertiajs/react';
import { ChartColumn, Paperclip, Sticker as StickerIcon } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useEffect, useId, useRef, useState } from 'react';
import { AttachedPoll, PollDialog } from '@/components/polls/poll-field';
import { StickerPanel, type StickerTab } from '@/components/stickers/sticker-panel';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import type { PollDraft } from '@/lib/polls/types';
import { pollErrorIn } from '@/lib/polls/votes';
import type { CommentStickers } from '@/lib/stickers/use-comment-stickers';
import type { PageProps } from '@/types';

interface CommentToolsProps {
    /** The bare ImagesField the attach button opens, for a form that takes files. */
    attach?: { inputId: string; errorId: string; disabled: boolean };
    poll: PollDraft | null;
    onPoll: (poll: PollDraft | null) => void;
    errors: Partial<Record<string, string>>;
    /** What may be sent as a comment of its own; null while the site has stickers switched off. */
    stickers: CommentStickers | null;
    /** Something else is on its way, which a sticker would take the place of. */
    held: boolean;
    /** The send button, and what stands beside it. */
    children: ReactNode;
}

/**
 * The one line under a comment's field: what can be attached on the left, the send button on the right,
 * so that a phone shows the button above its keyboard while the comment is written.
 */
export function CommentTools({ attach, poll, onPoll, errors, stickers, held, children }: CommentToolsProps) {
    const t = useT();
    const { enabledFeatures } = usePage<PageProps>().props;
    const [writingPoll, setWritingPoll] = useState(false);
    const editPoll = useRef<HTMLButtonElement>(null);
    const [panelOpen, setPanelOpen] = useState(false);
    const [tab, setTab] = useState<StickerTab>('words');
    const panelId = useId();
    const panelButton = useRef<HTMLButtonElement>(null);
    const panel = useRef<HTMLDivElement>(null);

    // It opens under the button, which is often at the foot of the screen.
    useEffect(() => {
        if (panelOpen) {
            panel.current?.scrollIntoView({ block: 'nearest' });
        }
    }, [panelOpen]);

    const closeOnEscape = (event: KeyboardEvent) => {
        if (event.key === 'Escape' && panelOpen) {
            setPanelOpen(false);
            panelButton.current?.focus();
        }
    };
    const closeOnceSent = async (sent: Promise<boolean>) => {
        if (await sent) {
            setPanelOpen(false);
        }
    };

    return (
        <>
            {/* Switched off meanwhile, a poll already written still has to be seen, to be taken off. */}
            {poll !== null && <AttachedPoll editButton={editPoll} draft={poll} error={pollErrorIn(errors)} onEdit={() => setWritingPoll(true)} onRemove={() => onPoll(null)} />}
            <div className="flex flex-wrap items-center gap-2">
                <div className="-ml-2 flex">
                    {attach !== undefined && (
                        <Tip label={t('Attach a file')}>
                            <Button variant="ghost" size="icon" tone="muted" aria-describedby={attach.errorId} disabled={attach.disabled} onClick={() => document.getElementById(attach.inputId)?.click()}>
                                <Paperclip className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                    {stickers !== null && (
                        <Tip label={t('Stickers')}>
                            <Button ref={panelButton} variant="ghost" size="icon" tone="muted" aria-expanded={panelOpen} aria-controls={panelOpen ? panelId : undefined} onClick={() => setPanelOpen(!panelOpen)} onKeyDown={closeOnEscape}>
                                <StickerIcon className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                    {enabledFeatures.polls && poll === null && (
                        <Tip label={t('Attach a poll')}>
                            <Button variant="ghost" size="icon" tone="muted" onClick={() => setWritingPoll(true)}>
                                <ChartColumn className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                </div>
                <div className="ml-auto flex max-w-full flex-wrap items-center justify-end gap-x-3 gap-y-1">{children}</div>
            </div>
            {panelOpen && stickers !== null && (
                <div ref={panel} onKeyDown={closeOnEscape} className="scroll-mb-above-foot-2">
                    {stickers.error !== null && (
                        <p role="alert" className="pb-2 text-sm text-destructive">
                            {stickers.error}
                        </p>
                    )}
                    <StickerPanel
                        id={panelId}
                        offered={stickers.offered}
                        tab={tab}
                        onTab={setTab}
                        words={stickers.words}
                        typedTooLong={stickers.typedTooLong}
                        sending={held || stickers.sending}
                        onWords={stickers.onWords}
                        onSend={(look) => void closeOnceSent(stickers.sendLook(look))}
                        onSendPicture={(picture) => void closeOnceSent(stickers.sendPicture(picture))}
                    />
                </div>
            )}
            {writingPoll && <PollDialog draft={poll} focusAfter={editPoll} onDone={onPoll} onClose={() => setWritingPoll(false)} />}
        </>
    );
}
