import { Bookmark, BookmarkX, CalendarPlus, Copy, ListTodo, NotebookPen, Pencil, Reply, TextSelect, Trash2, Users } from 'lucide-react';
import { useLayoutEffect, useRef } from 'react';
import { ActionSheet, SHEET_GROUP, SHEET_ITEM } from './action-sheet';
import { CopyLinkButton } from './copy-link-item';
import { SHEET_TARGET } from './reveal-bar';
import type { SelectableText } from './select-text-sheet';
import type { ReactionChip, ReactionOption } from '@/lib/reactions/types';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { ReactionPicker } from '@/components/reactions/reaction-bar';

export { SHEET_GROUP, SHEET_ITEM };

const SUBJECT_LIMIT = 140;

/**
 * One answer for the sheet's item and the row's gate: split, the gate can open a sheet with nothing
 * in it. Feature-detected because the clipboard is a secure-context API — a site served over plain
 * http has no `navigator.clipboard` at all, and an offer that silently does nothing is worse than
 * none.
 */
export function canCopyText(body: string): boolean {
    return body.trim() !== '' && typeof navigator.clipboard?.writeText === 'function';
}

/** Whether a link can be offered — the clipboard alone decides; every row has an address. */
export function canCopyLink(): boolean {
    return typeof navigator.clipboard?.writeText === 'function';
}

/** Absolute from the page's origin, as every href the pages carry is. */
export function rowLink(path: string): string {
    return new URL(path, window.location.href).toString();
}

export interface RowSheetProps {
    body: string;
    /** Who wrote the row and when, drawn again beside the body when it is offered for selection. */
    author?: SelectableText['author'];
    createdAt?: string;
    images?: { thumbnailUrl: string }[];
    files?: { name: string }[];
    /** The row's chips as it draws them — taps still on the wire included. */
    chips: ReactionChip[];
    vocabulary: ReactionOption[];
    canReact: boolean;
    onToggle: (emoji: string, mine: boolean) => void;
    /** Absent for a reader the names are not offered to; given, called with the row for focus to return to. */
    onShowReactors?: (returnFocusTo: HTMLElement | null) => void;
    /** Absent where the row cannot be answered in place. */
    onReply?: () => void;
    /** Absent where the row cannot be put aside to read later. */
    save?: { saved: boolean; onToggle: () => void };
    /** Absent where the row cannot be put in a calendar. */
    onAddToCalendar?: () => void;
    /** Absent where the row cannot be made into a to-do. */
    onAddToTodos?: () => void;
    /** Absent where the row cannot be made into a topic or a diary. */
    keep?: { label: string; onKeep: () => void };
    /** Absent where the reader may not edit the row; called with the row for the dialog to return focus to. */
    onEdit?: (returnFocusTo: HTMLElement | null) => void;
    /** Absent where the reader may not delete the row; called with the row for the confirmation to return focus to. */
    onDelete?: (returnFocusTo: HTMLElement | null) => void;
    /** Absent where the row has no address of its own. */
    link?: () => string;
    /** Where focus goes when the sheet closes: the row that was pressed, which must carry PRESS_ROW for the mark the sheet sets on it to show. */
    returnFocusTo: HTMLElement | null;
    /** Asked to show the row's words on their own, selectable, once the sheet has left. */
    onSelectText: (text: SelectableText) => void;
    onClose: () => void;
    /** The sheet's name for a screen reader; the default names a post. */
    title?: string;
    /** A surface whose rows are not posts names the delete for what it removes. */
    deleteLabel?: string;
}

/** Whether a press on a row has anything to open: the sheet's own gate, so a press never raises an empty one. */
export function rowSheetOpens(props: { body: string; chips: ReactionChip[]; canReact: boolean; onShowReactors?: unknown; onReply?: unknown; save?: unknown; onDelete?: unknown; link?: unknown }): boolean {
    return (
        props.canReact ||
        props.onReply !== undefined ||
        props.save !== undefined ||
        props.onDelete !== undefined ||
        (props.onShowReactors !== undefined && props.chips.length > 0) ||
        props.body.trim() !== '' ||
        (props.link !== undefined && canCopyLink())
    );
}

/**
 * Copying and selecting are offered to everyone, a reader who may not post included, since the row
 * suppresses the selection lens. Every choice that opens something closes the sheet before that
 * arrives: two modals over each other would fight over the focus. A copied link is answered in the sheet.
 */
export function RowSheet({ body, author, createdAt, images, files, chips, vocabulary, canReact, onToggle, onShowReactors, onReply, save, onAddToCalendar, onAddToTodos, keep, onEdit, onDelete, link, returnFocusTo, onSelectText, onClose, title, deleteLabel }: RowSheetProps) {
    const t = useT();
    const canCopy = canCopyText(body);
    const canLink = link !== undefined && canCopyLink();
    const hasBody = body.trim() !== '';
    // Replying takes the focus to the field it opens, and the closing sheet must not take it back to the row.
    const back = useRef(returnFocusTo);
    useLayoutEffect(() => {
        back.current = returnFocusTo;
        if (returnFocusTo === null) {
            return;
        }
        returnFocusTo.setAttribute(SHEET_TARGET, '');

        return () => returnFocusTo.removeAttribute(SHEET_TARGET);
    }, [returnFocusTo]);
    const thumbnail = images?.[0]?.thumbnailUrl;
    // Enough to tell the row from its neighbours, not to read it: the sheet's description is read out whole, so it is cut here rather than by the line's width.
    const words = hasBody ? [...body.trim().replace(/\s+/g, ' ')].slice(0, SUBJECT_LIMIT).join('') : (files?.[0]?.name ?? (thumbnail !== undefined ? t('Image') : ''));
    const subject =
        author !== undefined || words !== '' ? (
            <p className="flex min-w-0 items-center gap-2 text-sm">
                {author !== undefined && <span className="max-w-1/2 shrink-0 truncate">{author?.name ?? t('%Withdrawn_member%')}</span>}
                {author !== undefined && words !== '' && ' '}
                {thumbnail !== undefined && <img src={thumbnail} alt="" className="size-5 shrink-0 rounded object-cover" />}
                {words !== '' && <span className="min-w-0 truncate text-muted-foreground">{words}</span>}
            </p>
        ) : undefined;

    return (
        <ActionSheet open openedByPress onOpenChange={(next) => !next && onClose()} title={title ?? t('Post actions')} subject={subject} scrim="light" returnFocusTo={back}>
            {canReact && vocabulary.length > 0 && (
                <div className="pb-2">
                    <ReactionPicker
                        size="sheet"
                        chips={chips}
                        vocabulary={vocabulary}
                        onPick={(emoji, mine) => {
                            onToggle(emoji, mine);
                            onClose();
                        }}
                    />
                </div>
            )}

            {(onReply !== undefined || save !== undefined || onEdit !== undefined || (onShowReactors !== undefined && chips.length > 0) || hasBody || canCopy || canLink) && (
                <div className={SHEET_GROUP}>
                    {onReply !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                back.current = null;
                                onClose();
                                onReply();
                            }}
                        >
                            <Reply className="size-5 shrink-0" aria-hidden />
                            {t('Reply')}
                        </button>
                    )}

                    {save !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                save.onToggle();
                                onClose();
                            }}
                        >
                            {save.saved ? <BookmarkX className="size-5 shrink-0" aria-hidden /> : <Bookmark className="size-5 shrink-0" aria-hidden />}
                            {save.saved ? t('Take out of Read later') : t('Read later')}
                        </button>
                    )}

                    {onAddToCalendar !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                back.current = null;
                                onClose();
                                onAddToCalendar();
                            }}
                        >
                            <CalendarPlus className="size-5 shrink-0" aria-hidden />
                            {t('Add to the calendar')}
                        </button>
                    )}

                    {onAddToTodos !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                back.current = null;
                                onClose();
                                onAddToTodos();
                            }}
                        >
                            <ListTodo className="size-5 shrink-0" aria-hidden />
                            {t('Add to the to-dos')}
                        </button>
                    )}

                    {keep !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                back.current = null;
                                onClose();
                                keep.onKeep();
                            }}
                        >
                            <NotebookPen className="size-5 shrink-0" aria-hidden />
                            {keep.label}
                        </button>
                    )}

                    {onEdit !== undefined && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                onClose();
                                onEdit(returnFocusTo);
                            }}
                        >
                            <Pencil className="size-5 shrink-0" aria-hidden />
                            {t('Edit')}
                        </button>
                    )}

                    {onShowReactors !== undefined && chips.length > 0 && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                onClose();
                                onShowReactors(returnFocusTo);
                            }}
                        >
                            <Users className="size-5 shrink-0" aria-hidden />
                            {t('See who reacted')}
                        </button>
                    )}

                    {hasBody && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                onClose();
                                onSelectText({ body, author, createdAt });
                            }}
                        >
                            <TextSelect className="size-5 shrink-0" aria-hidden />
                            {t('Select text')}
                        </button>
                    )}

                    {canCopy && (
                        <button
                            type="button"
                            className={SHEET_ITEM}
                            onClick={() => {
                                // A refusal — the permission denied, the document not focused —
                                // leaves the body where it is.
                                void navigator.clipboard.writeText(body).catch(() => {});
                                onClose();
                            }}
                        >
                            <Copy className="size-5 shrink-0" aria-hidden />
                            {t('Copy text')}
                        </button>
                    )}

                    {canLink && <CopyLinkButton link={link} label={t('Copy link')} onCopied={onClose} className={SHEET_ITEM} />}
                </div>
            )}

            {onDelete !== undefined && (
                // A frame of its own: the only choice here that cannot be taken back does not stand
                // among the ones that can.
                <div className={cn(SHEET_GROUP, 'mt-1')}>
                    <button
                        type="button"
                        className={cn(SHEET_ITEM, 'text-destructive')}
                        onClick={() => {
                            onClose();
                            onDelete(returnFocusTo);
                        }}
                    >
                        <Trash2 className="size-5 shrink-0" aria-hidden />
                        {deleteLabel ?? t('Delete')}
                    </button>
                </div>
            )}
        </ActionSheet>
    );
}
