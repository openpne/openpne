import { Paperclip, Reply, SendHorizontal, X } from 'lucide-react';
import { type ChangeEvent, type FormEvent, useEffect, useRef, useState } from 'react';
import { BLEED_EDGES } from '@/components/card';
import { useComposerEngaged } from '@/components/compose/compose-sheet-action';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { useImageUpload } from '@/components/images-field';
import { shrink } from '@/lib/image-shrink';
import { Spinner } from '@/components/spinner';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { useComposerHeight } from '@/lib/chat/use-composer-height';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { acceptPicks, isPicture, MAX_POST_IMAGES, sizeLabel, withinAttachmentCap } from '@/lib/image-picks';
import { safeUrl } from '@/lib/safe-url';
import { useDropTarget } from '@/lib/use-drop-target';
import { type DraftMention, toPayload, type MentionPayloadRow } from '@/lib/mention-draft';
import type { TalkMessage } from './types';
import { cn } from '@/lib/utils';

/** The bag's verdict on the attachments: per-file rules come back keyed `images.N`, not `images`. */
function imageErrorIn(errors: Record<string, string>): string {
    return Object.entries(errors)
        .filter(([key, message]) => message && (key === 'images' || key.startsWith('images.')))
        .map(([, message]) => message)
        .join(' ');
}

function replyPreview(message: TalkMessage, imageLabel: string, fileLabel: string): string {
    const body = message.body.trim();

    return body !== '' ? body : message.images.length > 0 ? imageLabel : message.files.length > 0 ? fileLabel : '';
}

/**
 * The draft survives a refusal: nothing is cleared until the message is written, so a retry still
 * carries the body, the mention drafts, the picked files and the staged reply. `replyTo` is the
 * page's — clearing it on a successful send is the page's too, since the reply id rides that send.
 */
export function TalkComposer({
    groupId,
    groupName,
    replyTo,
    onCancelReply,
    onSend,
}: {
    groupId: number;
    groupName: string;
    replyTo: TalkMessage | null;
    onCancelReply: () => void;
    onSend: (body: string, mentions: MentionPayloadRow[], images: File[]) => Promise<void>;
}) {
    const t = useT();
    const upload = useImageUpload();
    const form = useComposerEngaged();
    const [body, setBody] = useState('');
    const [mentions, setMentions] = useState<DraftMention[]>([]);
    const [images, setImages] = useState<File[]>([]);
    const [previews, setPreviews] = useState<string[]>([]);
    const [shrinking, setShrinking] = useState(false);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [capNote, setCapNote] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const fileInput = useRef<HTMLInputElement>(null);
    useComposerHeight(form);
    // Mirrors the selection for the shrinks running over it, and written through select() rather than
    // on render, so an await resuming before the next render still reads what is held now.
    const held = useRef<File[]>([]);

    const select = (next: File[]) => {
        held.current = next;
        setImages(next);
    };

    useEffect(() => {
        const urls = images.map((image) => (isPicture(image, upload.accept) ? (safeUrl(URL.createObjectURL(image), ['blob:']) ?? '') : ''));
        setPreviews(urls);

        return () => urls.forEach((url) => url !== '' && URL.revokeObjectURL(url));
    }, [images, upload.accept]);

    // MentionTextarea keeps its textarea ref private, so the composer's form is the handle that
    // reaches the caret.
    useEffect(() => {
        if (replyTo === null) {
            return;
        }

        form.current?.querySelector('textarea')?.focus();
    }, [replyTo, form]);

    const attach = (event: ChangeEvent<HTMLInputElement>) => {
        const picked = Array.from(event.target.files ?? []);
        // The strip below is the visible selection; the input itself must never retain one.
        event.target.value = '';
        void add(picked);
    };

    const add = async (picked: File[]) => {
        if (picked.length === 0) {
            return;
        }
        const { files: fitting, refused: oversized } = withinAttachmentCap(picked, upload);
        const { files: next, refused } = acceptPicks(held.current, fitting, MAX_POST_IMAGES);
        setCapNote(
            oversized
                ? t('A file can be up to :size.', { size: sizeLabel(upload.attachmentMaxBytes) })
                : refused
                  ? t('You can attach up to :max files.', { max: MAX_POST_IMAGES })
                  : null,
        );
        const accepted = next.slice(held.current.length);
        if (accepted.length === 0) {
            return;
        }
        // The raw files enter the state immediately, so a submit racing the shrink sends the
        // originals (answered by the now-visible server validation) rather than dropping them.
        select(next);
        setShrinking(true);
        try {
            const shrunk = new Map<File, File>();
            for (const raw of accepted) {
                shrunk.set(raw, await shrink(raw, upload));
            }
            select(held.current.map((image) => shrunk.get(image) ?? image));
        } finally {
            setShrinking(false);
        }
    };

    const remove = (index: number) => {
        setCapNote(null);
        select(held.current.filter((_, i) => i !== index));
    };

    // A drop on the bar or a file-only paste into it attaches the way the button does, and is
    // ignored while the button is: a send in flight would reset what landed during it.
    const dragging = useDropTarget(form, { onFiles: add, enabled: !sending && images.length < MAX_POST_IMAGES, paste: true });

    const nothingToSend = body.trim() === '' && images.length === 0;
    useUnsavedGuard(!nothingToSend);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (sending || nothingToSend) {
            return;
        }

        setSending(true);
        setError(null);
        setCapNote(null);
        setFieldErrors({});
        try {
            // Converted at submit, over the value actually being sent: the draft positions a mention
            // by UTF-16 offset, and the server measures code points.
            await onSend(body, toPayload(mentions, body), images);
            setBody('');
            setMentions([]);
            // Disowns any shrink still running for the sent files, the same way remove() does.
            select([]);
            setShrinking(false);
            focusAfterSend(form.current?.querySelector('textarea'));
        } catch (failure) {
            const errors = failure instanceof SendFailed ? failure.errors : {};
            const tooLarge = failure instanceof SendFailed && failure.status === 413;
            setFieldErrors(errors);
            // The attachments render their own message; anything else — a refused reply id included —
            // surfaces here, and the staging stays for the member to resend or take back.
            setError(errors.body ?? errors.reply_to_message_id ?? (imageErrorIn(errors) === '' ? t(tooLarge ? 'Too large to send. Shorten the text or reduce the attachments.' : 'Could not send. Try again.') : null));
        } finally {
            setSending(false);
        }
    };

    const imageError = imageErrorIn(fieldErrors);
    // The server's verdict first: it explains why the message was refused, which a cap note does not.
    const attachmentNote = imageError || capNote;

    const replyName = replyTo === null ? '' : (replyTo.author?.name ?? t('%Withdrawn_member%'));
    const replyLine = replyTo === null ? '' : replyPreview(replyTo, t('Image'), t('File'));

    return (
        <form
            ref={form}
            onSubmit={submit}
            // Flush with the screen's foot, with the home-indicator strip taken as the last of its own
            // padding: stuck at that strip's height instead, the bar would have the conversation
            // scrolling through the band under it.
            className={cn(
                // The card's own edges, from the card: below lg both run to the screen, at lg both
                // come back inside the frame — they are one surface split by a border, not two.
                BLEED_EDGES,
                // The transition is for the bottom bar leaving when someone writes: the var
                // jumps, but the length it computes to is what animates.
                'sticky bottom-0 z-10 border-t border-border bg-background px-3 pt-2 pb-offset-2 transition-[padding-bottom] duration-200 motion-reduce:transition-none sm:px-4',
                dragging && 'ring-2 ring-ring ring-inset',
            )}
        >
            {dragging && <p className="pb-2 text-xs text-muted-foreground">{t('Drop a file here')}</p>}
            {error !== null && (
                <p role="alert" className="pb-2 text-sm text-destructive">
                    {error}
                </p>
            )}
            {replyTo !== null && (
                <div className="mb-2 flex items-center gap-2 rounded-lg border border-border bg-muted/40 py-1.5 pr-1.5 pl-3 text-sm">
                    <Reply className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                    <span className="shrink-0">{t('Replying to :name', { name: replyName })}</span>
                    {replyLine !== '' && <span className="min-w-0 truncate text-muted-foreground">{replyLine}</span>}
                    <Tip label={t('Cancel reply')}>
                        <button
                            type="button"
                            onClick={onCancelReply}
                            className="ml-auto shrink-0 rounded p-1 text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            <X className="size-4" aria-hidden />
                        </button>
                    </Tip>
                </div>
            )}
            {(images.length > 0 || attachmentNote !== null) && (
                <div className="pb-2">
                    {images.length > 0 && (
                        <ul className="flex gap-2">
                            {images.map((image, index) => (
                                <li key={`${image.name}-${index}`} className="relative w-16">
                                    {/* Alt-less: the remove button beside it is what names the attachment. */}
                                    {previews[index] !== undefined && previews[index] !== '' && (
                                        <img src={previews[index]} alt="" className="size-16 rounded-lg border border-border object-cover" />
                                    )}
                                    {previews[index] === '' && (
                                        <span className="flex size-16 flex-col items-center justify-center gap-1 rounded-lg border border-border bg-muted px-1 text-3xs text-muted-foreground">
                                            <Paperclip className="size-4 shrink-0" aria-hidden />
                                            <span className="w-full truncate text-center" title={image.name}>{image.name}</span>
                                        </span>
                                    )}
                                    <Tip label={t('Remove attachment :number', { number: index + 1 })}>
                                        <button
                                            type="button"
                                            onClick={() => remove(index)}
                                            disabled={sending}
                                            className="absolute -top-1.5 -right-1.5 flex size-6 items-center justify-center rounded-full border border-border bg-background text-muted-foreground shadow-sm transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                                        >
                                            <svg viewBox="0 0 16 16" className="size-3" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" aria-hidden="true">
                                                <path d="M3 3l10 10M13 3L3 13" />
                                            </svg>
                                        </button>
                                    </Tip>
                                </li>
                            ))}
                        </ul>
                    )}
                    {shrinking && <p className="mt-1 text-xs text-muted-foreground">{t('Processing attachments…')}</p>}
                    {attachmentNote !== null && (
                        <p role="alert" className="mt-1 text-xs text-destructive">
                            {attachmentNote}
                        </p>
                    )}
                </div>
            )}
            <div className="flex items-end gap-2">
                {/* The button is the whole control: the input carries no label and no tab stop of its own. */}
                <input ref={fileInput} type="file" multiple onChange={attach} tabIndex={-1} aria-hidden className="sr-only" />
                <Tip label={t('Attach a file')}>
                    <Button
                        variant="ghost"
                        size="icon"
                        tone="muted"
                        onClick={() => fileInput.current?.click()}
                        disabled={sending || images.length >= MAX_POST_IMAGES}
                        className="shrink-0"
                    >
                        <Paperclip className="size-5" aria-hidden />
                    </Button>
                </Tip>
                <div className="min-w-0 flex-1">
                    {/* No HTML maxlength: it counts UTF-16 units while the server's cap counts code
                        points, so it would cut astral-heavy text off early. */}
                    <MentionTextarea
                        aria-label={t('Message')}
                        placeholder={t('Message :name', { name: groupName })}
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
                </div>
                <Tip label={t('Send')}>
                    <Button type="submit" size="icon" disabled={sending || nothingToSend} aria-busy={sending} className="shrink-0">
                        {sending ? <Spinner size={5} /> : <SendHorizontal className="size-5" aria-hidden />}
                    </Button>
                </Tip>
            </div>
        </form>
    );
}
