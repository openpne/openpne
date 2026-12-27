import { ChartColumn, ChevronRight, Paperclip, SendHorizontal, Sticker as StickerIcon } from 'lucide-react';
import { type ChangeEvent, type FormEvent, type MouseEvent, type ReactNode, useEffect, useId, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { BLEED_EDGES } from '@/components/card';
import { AttachmentPreview } from '@/components/compose/attachment-preview';
import { useComposerEngaged } from '@/components/compose/compose-sheet-action';
import { useImageUpload } from '@/components/images-field';
import { shrink } from '@/lib/image-shrink';
import { StickerPanel, type StickerTab } from '@/components/stickers/sticker-panel';
import { usePollWriting } from '@/components/polls/poll-field';
import { Spinner } from '@/components/spinner';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { useComposerHeight } from '@/lib/chat/use-composer-height';
import { raiseHttpFailure } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { acceptPicks, isPicture, MAX_POST_IMAGES, sizeLabel, withinAttachmentCap } from '@/lib/image-picks';
import type { PollDraft } from '@/lib/polls/types';
import { pollErrorIn } from '@/lib/polls/votes';
import { submitKeyName } from '@/lib/submit-key';
import { focusAfterRemoval, pressOnce } from '@/lib/return-focus';
import { safeUrl } from '@/lib/safe-url';
import { fitsSticker, type OfferedPicture, type OfferedStickers, pictureToken } from '@/lib/stickers/layout';
import { useDropTarget } from '@/lib/use-drop-target';
import { cn } from '@/lib/utils';

/** The bag's verdict on the attachments: per-file rules come back keyed `images.N`, not `images`. */
function imageErrorIn(errors: Record<string, string>): string {
    return Object.entries(errors)
        .filter(([key, message]) => message && (key === 'images' || key.startsWith('images.')))
        .map(([, message]) => message)
        .join(' ');
}

const NOTHING_BESIDE: object = {};

/** How long a second press still belongs to the one that brought the buttons out. */
const SECOND_PRESS_MS = 400;

/** A task after an IME conversion ends in the form, once the field's own handlers have taken its text in. */
function nextConversionEnd(form: HTMLFormElement): Promise<void> {
    return new Promise((resolve) => {
        form.addEventListener('compositionend', () => setTimeout(resolve), { once: true });
    });
}

/**
 * The bar a conversation is written in, with its attachments; talk and direct messages differ in the
 * field they write with. The text leaves the field as it is sent, so what is typed while it is on its
 * way is the next message, and the answer, which can arrive in the middle of an IME conversion, leaves
 * the field alone. A refusal puts the text back, on a line before what was typed since; the picked files, the poll and
 * whatever the caller staged go only once the message is written.
 *
 * A sticker goes alone, leaving the picked files. One made of the words in the field takes them along as
 * a send does; one made of an offered word leaves the draft as it is.
 *
 * On a phone the buttons before the field give it their room from the moment it is touched, folded into one
 * that brings them back until the field is typed in again, or touched while empty: a draft wrapping anew
 * under the finger would put the caret elsewhere. Left empty, the field gives the room back; left with a
 * draft it keeps it. Never with the sticker panel open,
 * since one of them closes it.
 */
export function ChatComposer({
    onSend,
    onTake,
    onSendOffered,
    stickers = null,
    takesPoll = false,
    onPutBack,
    onStartOver,
    above,
    initialBody = '',
    beside = NOTHING_BESIDE,
    onBeside,
    field,
}: {
    /** `sticker` is the look the body is sent in, or names a picture (pictureToken); without one it is ordinary words. */
    onSend: (body: string, images: File[], sticker?: string, poll?: PollDraft) => Promise<void>;
    /** The text has left the field for a send, whose `onSend` may wait for the pictures; what is typed from here on is the next message. */
    onTake?: () => void;
    /** An offered word or a registered picture as a sticker, with what is written in the field staying there. */
    onSendOffered?: (words: string, sticker: string) => Promise<void>;
    /** Null while the site has stickers switched off. */
    stickers?: OfferedStickers | null;
    /** Whether a poll may go with a message here. */
    takesPoll?: boolean;
    /** The refused text is back in the field, and what was typed since stands `offset` further on. */
    onPutBack?: (offset: number) => void;
    /** Pressing send again there is no longer the refused message tried once more: the field was written in, or the panel closed. */
    onStartOver?: (from: 'field' | 'stickers') => void;
    /** Between the refusal and the attachments. */
    above?: ReactNode;
    /** What the field holds at first. */
    initialBody?: string;
    /** What the caller holds that belongs to the text, kept in this browser with it, and handed back through `onBeside`. */
    beside?: object;
    onBeside?: (beside: object) => void;
    /** With no HTML maxlength: it counts UTF-16 units while the server's cap counts code points, so it would cut astral-heavy text off early. */
    field: (body: string, setBody: (body: string) => void) => ReactNode;
}) {
    const t = useT();
    const upload = useImageUpload();
    const form = useComposerEngaged();
    const [body, setBody] = useState(initialBody);
    const [images, setImages] = useState<File[]>([]);
    const [previews, setPreviews] = useState<string[]>([]);
    const [poll, setPoll] = useState<PollDraft | null>(null);
    const [shrinking, setShrinking] = useState(false);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [capNote, setCapNote] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const pollWriting = usePollWriting({ draft: poll, onChange: setPoll, errors: fieldErrors, disabled: sending });
    const [panelOpen, setPanelOpen] = useState(false);
    const [tab, setTab] = useState<StickerTab>('words');
    // Stands until the field is written in: whichever was touched last, a word or the field, is what the looks show.
    const [picked, setPicked] = useState<string | null>(null);
    // What was used last: the field, or the buttons before it.
    const [writing, setWriting] = useState(initialBody !== '');
    const [inField, setInField] = useState(false);
    const panelId = useId();
    const panelButton = useRef<HTMLButtonElement>(null);
    const unfolder = useRef<HTMLButtonElement>(null);
    const tools = useRef<HTMLDivElement>(null);
    const unfoldedAt = useRef(-Infinity);
    const picks = useRef<HTMLUListElement>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const converting = useRef(false);
    useComposerHeight(form);
    // Mirrors the selection for the shrinks running over it, and written through select() rather than
    // on render, so an await resuming before the next render still reads what is held now.
    const held = useRef<File[]>([]);
    // Settles once every shrink begun so far has, since a drop can begin one while another runs; null while none does.
    const shrinks = useRef<Promise<unknown> | null>(null);

    const select = (next: File[]) => {
        held.current = next;
        setImages(next);
    };

    useEffect(() => {
        const urls = images.map((image) => (isPicture(image, upload.accept) ? (safeUrl(URL.createObjectURL(image), ['blob:']) ?? '') : ''));
        setPreviews(urls);

        return () => urls.forEach((url) => url !== '' && URL.revokeObjectURL(url));
    }, [images, upload.accept]);

    useEffect(() => {
        if (!panelOpen) {
            onStartOver?.('stickers');
        }
    }, [panelOpen, onStartOver]);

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
        // The raw files enter the state immediately, for their previews to show; a send waits for the shrunk ones.
        select(next);
        setShrinking(true);
        const run = shrinkAll(accepted);
        const all = Promise.allSettled([shrinks.current, run]);
        shrinks.current = all;
        await all;
        if (shrinks.current === all) {
            shrinks.current = null;
            setShrinking(false);
        }
        await run;
    };

    const shrinkAll = async (accepted: File[]) => {
        const shrunk = new Map<File, File>();
        for (const raw of accepted) {
            shrunk.set(raw, await shrink(raw, upload));
        }
        select(held.current.map((image) => shrunk.get(image) ?? image));
    };

    const remove = (index: number) => {
        setCapNote(null);
        select(held.current.filter((_, i) => i !== index));
        focusAfterRemoval(
            () => picks.current?.querySelectorAll<HTMLElement>('button'),
            index,
            () => form.current?.querySelector('textarea'),
        );
    };

    // A drop on the bar or a file-only paste into it attaches the way the button does, and is
    // ignored while the button is: a send in flight would reset what landed during it.
    const dragging = useDropTarget(form, { onFiles: add, enabled: !sending && images.length < MAX_POST_IMAGES, paste: true });

    const nothingToSend = body.trim() === '' && images.length === 0 && poll === null;
    const untouched = body === initialBody && images.length === 0 && poll === null;
    const unsaved = sending || !(nothingToSend || untouched);
    useUnsavedGuard(unsaved);

    // What is on its way counts until it is answered: the page may end before that.
    const [onItsWay, setOnItsWay] = useState<{ body: string; beside: object } | null>(null);
    const [besideAtFirst] = useState(beside);
    const [conversation] = useState(() => window.location.pathname);
    useKeptWriting(
        conversation,
        { body: initialBody, poll: null as PollDraft | null, beside: besideAtFirst, images: [] as File[] },
        useMemo(() => (onItsWay === null ? { body, poll, beside, images } : { body: body === '' ? onItsWay.body : `${onItsWay.body}\n${body}`, poll, beside: onItsWay.beside, images }), [body, poll, beside, images, onItsWay]),
        unsaved,
        (kept) => {
            setBody(kept.body);
            setPoll(kept.poll);
            onBeside?.(kept.beside);
        },
        initialBody === '' ? 'new' : 'begun',
    );

    const putBack = (unsent: string) => {
        const field = form.current?.querySelector('textarea');
        const since = field?.value ?? '';
        const text = unsent !== '' && since !== '' ? `${unsent}\n` : unsent;
        const caret = [field?.selectionStart ?? 0, field?.selectionEnd ?? 0] as const;
        // At once: a key pressed before a later render would write the field's old value over the text.
        flushSync(() => {
            setBody(text + since);
            setOnItsWay(null);
            // Nobody is in the field, and the buttons may be under a finger.
            if (document.activeElement !== field) {
                setWriting(false);
            }
            onPutBack?.(text.length);
        });
        field?.setSelectionRange(caret[0] + text.length, caret[1] + text.length);
    };

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (sending || nothingToSend) {
            return;
        }
        setBody('');
        onTake?.();
        await deliver(
            async () => {
                if (shrinks.current !== null) {
                    await shrinks.current;
                }
                await (poll === null ? onSend(body, held.current) : onSend(body, held.current, undefined, poll));
                setPoll(null);
                select([]);
            },
            body,
        );
    };

    const typed = body.trim();
    const typedFits = stickers !== null && fitsSticker(typed, stickers.maxLength);
    const stickerWords = picked ?? (typedFits ? typed : (stickers?.words[0] ?? ''));

    const sendSticker = async (look: string) => {
        if (sending) {
            return;
        }
        const fromField = picked === null && typedFits;
        if (fromField) {
            setBody('');
            onTake?.();
            // Keeps the looks showing what is on its way, over the field it has just left empty.
            setPicked(typed);
        }
        const sent = await deliver(async () => {
            await (fromField ? onSend(body, [], look) : onSendOffered?.(stickerWords, look));
        }, fromField ? body : null);
        if (sent) {
            setPanelOpen(false);
            setPicked(null);
        }
    };

    const sendPicture = async (picture: OfferedPicture) => {
        if (!sending && (await deliver(async () => onSendOffered?.(picture.name, pictureToken(picture)), null))) {
            setPanelOpen(false);
        }
    };

    /** `taken` is what left the field for this send, and comes back if it is refused; null for nothing. Answers whether it was sent. */
    const deliver = async (write: () => Promise<void>, taken: string | null): Promise<boolean> => {
        setSending(true);
        setOnItsWay(taken === null ? null : { body: taken, beside });
        setError(null);
        setCapNote(null);
        setFieldErrors({});
        try {
            await write();
            focusAfterSend(form.current?.querySelector('textarea'));

            return true;
        } catch (failure) {
            // Rewriting the field during a conversion breaks it. Asked again after each, since one key
            // can end a conversion and start the next.
            while (converting.current && form.current !== null) {
                await nextConversionEnd(form.current);
            }
            if (taken !== null) {
                setPicked(null);
                putBack(taken);
            }
            const errors = failure instanceof SendFailed ? failure.errors : {};
            if (failure instanceof SendFailed && failure.loginEnded) {
                raiseHttpFailure(failure.status);

                return false;
            }
            const tooLarge = failure instanceof SendFailed && failure.status === 413;
            const resting = failure instanceof SendFailed && failure.status === 503;
            setFieldErrors(errors);
            // The attachments render their own message; anything else — a refused reply id included —
            // surfaces here, and the staging stays for the member to resend or take back.
            setError(errors.body ?? errors.sticker ?? errors.reply_to_message_id ?? (imageErrorIn(errors) === '' && pollErrorIn(errors) === null ? t(tooLarge ? 'Too large to send. Shorten the text or reduce the attachments.' : resting ? 'Nothing can be written just now. Send it again in a while.' : 'Could not send. Try again.') : null));

            return false;
        } finally {
            setOnItsWay(null);
            setSending(false);
        }
    };

    const unfold = () => {
        unfoldedAt.current = performance.now();
        flushSync(() => setWriting(false));
        // The pressed button is gone. The field keeps the focus and the phone its keyboard; from elsewhere it goes on to what came out.
        const field = form.current?.querySelector('textarea');
        if (document.activeElement !== field) {
            (tools.current?.querySelector<HTMLButtonElement>('button:not(:disabled)') ?? field)?.focus();
        }
    };

    // A press takes the focus from the field, and the phone's keyboard with it, between one message and the next.
    const stayInField = (event: MouseEvent) => {
        event.preventDefault();
        const field = form.current?.querySelector('textarea');
        // Leaving the field is also what ended a conversion, and the text must not be sent from under one.
        if (converting.current && document.activeElement === field) {
            field?.blur();
            field?.focus({ preventScroll: true });
        }
    };

    const touchField = () => {
        if (body === '') {
            setWriting(true);
        }
    };

    // A lone button would only trade places with the one that folds it.
    const folds = writing && (inField || body !== '') && !panelOpen && (stickers !== null || takesPoll);
    const imageError = imageErrorIn(fieldErrors);
    // The server's verdict first: it explains why the message was refused, which a cap note does not.
    const attachmentNote = imageError || capNote;

    return (
        <form
            ref={form}
            onSubmit={submit}
            onKeyDown={(event) => {
                // An Escape during a conversion is the input method's, and one a mention list has taken arrives prevented.
                if (event.key === 'Escape' && panelOpen && !converting.current && !event.defaultPrevented) {
                    const inPanel = event.target instanceof Element && event.target.closest('[role="group"]') !== null;
                    setPanelOpen(false);
                    if (inPanel) {
                        panelButton.current?.focus();
                    }
                }
            }}
            onCompositionStart={() => {
                converting.current = true;
            }}
            onCompositionEnd={() => {
                converting.current = false;
            }}
            // Flush with the screen's foot, with the home-indicator strip taken as the last of its own
            // padding: stuck at that strip's height instead, the bar would have the conversation
            // scrolling through the band under it.
            data-composer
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
            {above}
            {pollWriting.row !== null && <div className="pb-2">{pollWriting.row}</div>}
            {(images.length > 0 || attachmentNote !== null) && (
                <div className="pb-2">
                    {images.length > 0 && (
                        <ul ref={picks} className="flex gap-2">
                            {images.map((image, index) => (
                                <li key={`${image.name}-${index}`} className="relative w-16">
                                    <AttachmentPreview src={previews[index]} name={image.name} />
                                    <Tip label={t('Remove attachment :number', { number: index + 1 })}>
                                        <button
                                            type="button"
                                            onKeyDown={pressOnce}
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
            {panelOpen && stickers !== null && (
                <StickerPanel
                    id={panelId}
                    className="mb-2"
                    offered={stickers}
                    tab={tab}
                    onTab={setTab}
                    words={stickerWords}
                    typedTooLong={picked === null && typed !== '' && !typedFits}
                    sending={sending}
                    onWords={setPicked}
                    onSend={(look) => void sendSticker(look)}
                    onSendPicture={(picture) => void sendPicture(picture)}
                />
            )}
            <div className="flex items-end gap-2">
                {/* The button is the whole control: the input carries no label and no tab stop of its own. */}
                <input ref={fileInput} type="file" multiple onChange={attach} tabIndex={-1} aria-hidden className="sr-only" />
                {folds && (
                    <Tip label={t('Show the buttons')}>
                        <Button
                            ref={unfolder}
                            variant="ghost"
                            size="icon"
                            tone="muted"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={unfold}
                            onBlur={() => setInField(false)}
                            className="-mx-2 shrink-0 sm:hidden"
                        >
                            <ChevronRight className="size-5" aria-hidden />
                        </Button>
                    </Tip>
                )}
                <div
                    ref={tools}
                    // A wide window hides none of them, and one narrowed later must not hide the one in use.
                    onFocus={() => setWriting(false)}
                    // An Enter held on the button that brought these out goes on into them.
                    onKeyDown={(event) => event.repeat && event.key === 'Enter' && event.preventDefault()}
                    className={cn('flex shrink-0', folds && 'max-sm:hidden')}
                >
                    <Tip label={t('Attach a file')}>
                        <Button
                            variant="ghost"
                            size="icon"
                            tone="muted"
                            onClick={() => {
                                // It comes out where the pressed one was, so a double press lands on it.
                                if (performance.now() - unfoldedAt.current > SECOND_PRESS_MS) {
                                    fileInput.current?.click();
                                }
                            }}
                            disabled={sending || images.length >= MAX_POST_IMAGES}
                            className="shrink-0"
                        >
                            <Paperclip className="size-5" aria-hidden />
                        </Button>
                    </Tip>
                    {stickers !== null && (
                        <Tip label={t('Stickers')}>
                            <Button
                                ref={panelButton}
                                variant="ghost"
                                size="icon"
                                tone="muted"
                                aria-expanded={panelOpen}
                                aria-controls={panelOpen ? panelId : undefined}
                                onClick={() => {
                                    setWriting(false);
                                    setPanelOpen(!panelOpen);
                                }}
                                className="shrink-0"
                            >
                                <StickerIcon className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                    {takesPoll && (
                        <Tip label={t('Attach a poll')}>
                            <Button ref={pollWriting.start} variant="ghost" size="icon" tone="muted" onClick={pollWriting.write} disabled={sending} className="shrink-0">
                                <ChartColumn className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                </div>
                <div
                    onFocus={() => {
                        setInField(true);
                        touchField();
                    }}
                    // Reached with Tab from an empty field, the button that brings the others out must not vanish under the focus.
                    onBlur={(event) => setInField(event.relatedTarget !== null && event.relatedTarget === unfolder.current)}
                    // Touched again after the buttons were brought out, it has the focus already.
                    onClick={touchField}
                    className="min-w-0 flex-1"
                >
                    {field(body, (next) => {
                        setBody(next);
                        onStartOver?.('field');
                        setPicked(null);
                        setWriting(true);
                    })}
                </div>
                {/* A disabled button hears no press, so what stands around it does. */}
                <span onMouseDown={stayInField} className="flex shrink-0">
                    <Tip label={t('Send')} keys={submitKeyName()}>
                        <Button type="submit" size="icon" disabled={sending || nothingToSend} aria-busy={sending} className="shrink-0">
                            {sending ? <Spinner size={5} /> : <SendHorizontal className="size-5" aria-hidden />}
                        </Button>
                    </Tip>
                </span>
            </div>
            {pollWriting.dialog}
        </form>
    );
}
