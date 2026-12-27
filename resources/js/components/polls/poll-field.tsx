import { usePage } from '@inertiajs/react';
import { ChartColumn, X } from 'lucide-react';
import { type ClipboardEvent, type CSSProperties, type FormEvent, type ReactNode, type RefObject, useId, useMemo, useRef, useState } from 'react';
import { useSiteZoneHint } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { CheckboxField, Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { POLL_LIMITS, type PollDraft } from '@/lib/polls/types';
import { choiceLines, isLongChoice, pasteLines, pollErrorIn, usableOptions } from '@/lib/polls/votes';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';

/** A poll for the post a form writes: a button, and the poll in its place once it is written. */
export function PollField({ draft, onChange, errors }: { draft: PollDraft | null; onChange: (draft: PollDraft | null) => void; errors: Partial<Record<string, string>> }) {
    const t = useT();
    const { enabledFeatures } = usePage<PageProps>().props;
    const { row, dialog, write, start } = usePollWriting({ draft, onChange, errors });

    // Switched off meanwhile, a poll already written still has to be seen, to be taken off.
    if (!enabledFeatures.polls && row === null) {
        return null;
    }

    return (
        <div>
            {row ?? (
                <Button ref={start} variant="outline" onClick={write}>
                    <ChartColumn className="size-4" aria-hidden />
                    {t('Attach a poll')}
                </Button>
            )}
            {dialog}
        </div>
    );
}

/**
 * What a form shows of the poll it writes: `row` for one attached or left half-written, null without either,
 * and `dialog`, which `write` opens. `start` is for the button that begins one, where the focus goes once the row
 * is gone. Closed other than by Cancel, the dialog keeps what was written, so that
 * the page under it can be read and copied from.
 */
export function usePollWriting({ draft, onChange, errors, disabled = false }: { draft: PollDraft | null; onChange: (draft: PollDraft | null) => void; errors: Partial<Record<string, string>>; disabled?: boolean }): { row: ReactNode; dialog: ReactNode; write: () => void; start: RefObject<HTMLButtonElement | null> } {
    const t = useT();
    const edit = useRef<HTMLButtonElement>(null);
    const start = useRef<HTMLButtonElement>(null);
    // Asked once the dialog is gone, when the row may have gone with it.
    const focusAfter = useMemo(() => ({ get current() { return edit.current ?? start.current; } }), []);
    const [begun, setBegun] = useState<{ open: boolean; onAttached: boolean } | null>(null);
    // Changes put aside to a poll that has since gone with its post are not a poll for the next one.
    const writing = begun !== null && !begun.open && begun.onAttached && draft === null ? null : begun;
    const unfinished = writing !== null && !writing.open;
    // The refusal is of the poll that was sent, and not of one begun since.
    const error = draft === null ? null : pollErrorIn(errors);
    const write = () => setBegun({ open: true, onAttached: draft !== null });

    return {
        write,
        start,
        row:
            draft === null && !unfinished ? null : (
                <div>
                    <div className="flex items-center gap-2 rounded-lg border border-border bg-muted/40 py-1 pr-1 pl-3 text-sm">
                        <ChartColumn className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                        <span className="min-w-0 flex-1">
                            {draft !== null && <span className="block truncate">{draft.question}</span>}
                            {unfinished && <span className="block text-muted-foreground">{draft === null ? t('An unfinished poll, not attached yet') : t('Unfinished changes, not in the poll yet')}</span>}
                        </span>
                        <Button ref={edit} variant="link" size="sm" disabled={disabled} onClick={write}>
                            {unfinished ? t('Continue writing') : t('Edit')}
                        </Button>
                        <Tip label={draft === null ? t('Discard the unfinished poll') : t('Take the poll off')}>
                            <Button
                                variant="ghost"
                                size="icon"
                                tone="muted"
                                className="size-9"
                                disabled={disabled}
                                onClick={() => {
                                    setBegun(null);
                                    if (draft !== null) {
                                        onChange(null);
                                    }
                                    requestAnimationFrame(() => start.current?.focus({ preventScroll: true }));
                                }}
                            >
                                <X className="size-4" aria-hidden />
                            </Button>
                        </Tip>
                    </div>
                    {error !== null && (
                        <p role="alert" className="mt-1 text-xs text-destructive">
                            {error}
                        </p>
                    )}
                </div>
            ),
        dialog: writing !== null && (
            <PollDialog open={writing.open} draft={draft} focusAfter={focusAfter} onDone={onChange} onLeave={() => setBegun({ open: false, onAttached: draft !== null })} onEnd={() => setBegun(null)} />
        ),
    };
}

/** `onLeave` closes it with something written, which it holds while it stays mounted; `onEnd` with nothing to keep. */
function PollDialog({ open, draft, focusAfter, onDone, onLeave, onEnd }: { open: boolean; draft: PollDraft | null; focusAfter: RefObject<HTMLElement | null>; onDone: (draft: PollDraft) => void; onLeave: () => void; onEnd: () => void }) {
    const t = useT();
    const [question, setQuestion] = useState(draft?.question ?? '');
    // Keyed by its own number, so taking a line out leaves the others' fields as they are.
    const lines = useRef(0);
    const line = (value = '') => ({ key: lines.current++, value });
    const [options, setOptions] = useState(() => (draft?.options ?? ['', '', '']).map(line));
    // The choices as one text, a line each, while they are written that way; null while each has its field.
    const [text, setText] = useState<string | null>(null);
    const [multiple, setMultiple] = useState(draft?.multiple ?? false);
    const [names, setNames] = useState(draft?.names ?? true);
    const [ends, setEnds] = useState((draft?.closes_at ?? null) !== null);
    const [closesAt, setClosesAt] = useState(draft?.closes_at ?? '');
    const [error, setError] = useState<string | null>(null);
    const list = useRef<HTMLDivElement>(null);
    const linesHintId = useId();
    const errorId = useId();
    const zoneHintId = useId();
    const zoneHint = useSiteZoneHint(closesAt);
    const values = text === null ? options.map((option) => option.value) : choiceLines(text);
    const was = draft ?? { question: '', options: [], multiple: false, names: true, closes_at: null };
    const written =
        question !== was.question ||
        values.filter((value) => value !== '').join('\n') !== was.options.join('\n') ||
        multiple !== was.multiple ||
        names !== was.names ||
        ends !== (was.closes_at !== null) ||
        (ends && closesAt !== was.closes_at);
    useUnsavedGuard(written);

    const submit = (event: FormEvent) => {
        // The dialog stands in a form of its own over the one it writes for, and React hands its submit up to that.
        event.preventDefault();
        event.stopPropagation();
        const choices = usableOptions(values);
        const long = choices.find(isLongChoice);
        if (question.trim() === '') {
            setError(t('Write a question.'));
        } else if (choices.length < POLL_LIMITS.minOptions) {
            setError(t('Write at least two different choices.'));
        } else if (choices.length > POLL_LIMITS.maxOptions) {
            setError(t('A poll can have up to :max choices. There are :count now.', { max: POLL_LIMITS.maxOptions, count: choices.length }));
        } else if (long !== undefined) {
            setError(t('A choice can be up to :max characters. Shorten “:choice”.', { max: POLL_LIMITS.label, choice: `${[...long].slice(0, 20).join('')}…` }));
        } else if (ends && closesAt === '') {
            setError(t('Choose when the poll ends.'));
        } else {
            onDone({ question: question.trim(), options: choices, multiple, names, closes_at: ends ? closesAt : null });
            onEnd();
        }
    };
    const close = () => {
        setError(null);
        (written ? onLeave : onEnd)();
    };

    const focusLine = (index: number) => requestAnimationFrame(() => list.current?.querySelectorAll('input')[index]?.focus());
    const add = () => {
        setOptions((current) => (current.length < POLL_LIMITS.maxOptions ? [...current, line()] : current));
        focusLine(options.length);
    };
    const paste = (event: ClipboardEvent<HTMLInputElement>, index: number) => {
        const { value, selectionStart, selectionEnd } = event.currentTarget;
        const lines = choiceLines(value.slice(0, selectionStart ?? value.length) + event.clipboardData.getData('text/plain') + value.slice(selectionEnd ?? value.length));
        if (choiceLines(event.clipboardData.getData('text/plain')).length < 2) {
            return;
        }
        event.preventDefault();
        setOptions(pasteLines(values, index, lines).map(line));
        focusLine(index + lines.length - 1);
    };
    const writeAsText = () => {
        setText(values.filter((value) => value.trim() !== '').join('\n'));
        requestAnimationFrame(() => list.current?.querySelector('textarea')?.focus());
    };
    const writeEach = () => {
        setOptions([...values, '', '', ''].slice(0, Math.max(3, values.length)).map(line));
        setText(null);
        focusLine(0);
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && close()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                className="top-[calc(1rem+var(--viewport-pan,0px))] max-h-[calc(100dvh-2rem)] overflow-y-auto"
                onOpenAutoFocus={focusDialogOnTouch}
                focusAfter={focusAfter}
                // An Escape that settles a conversion is the input method's.
                onEscapeKeyDown={(event) => (event.isComposing || event.keyCode === 229) && event.preventDefault()}
            >
                <form onSubmit={submit} className="space-y-4">
                    <DialogTitle asChild>
                        <Heading as="h2" variant="section">
                            {t('Attach a poll')}
                        </Heading>
                    </DialogTitle>
                    <Field label={t('Question')}>
                        <Input value={question} maxLength={POLL_LIMITS.question} autoComplete="off" onChange={(event) => setQuestion(event.target.value)} />
                    </Field>
                    <fieldset>
                        <legend className="text-sm">{t('Choices (up to :max)', { max: POLL_LIMITS.maxOptions })}</legend>
                        <div ref={list} className="mt-2">
                            {text !== null ? (
                                <>
                                    <Textarea rows={7} value={text} aria-label={t('Choices, one a line')} aria-describedby={linesHintId} onChange={(event) => setText(event.target.value)} />
                                    <p id={linesHintId} className="mt-1 text-xs text-muted-foreground">
                                        {t('Write one choice a line. Closed with ×, this keeps what you wrote, so you can go and copy from the page.')}
                                    </p>
                                    <Button variant="link" onClick={writeEach} className="-ml-5">
                                        {t('Write them one by one')}
                                    </Button>
                                </>
                            ) : (
                                // Tab goes from line to line and on to adding one; the buttons that take a line out come after, each drawn beside its line.
                                <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-y-2">
                                    {options.map((option, index) => (
                                        <Input
                                            key={option.key}
                                            className="col-start-1 row-start-(--line)"
                                            style={{ '--line': index + 1 } as CSSProperties}
                                            value={option.value}
                                            autoComplete="off"
                                            aria-label={t('Choice :number', { number: index + 1 })}
                                            onChange={(event) => setOptions(options.map((other) => (other === option ? { ...other, value: event.target.value } : other)))}
                                            onPaste={(event) => paste(event, index)}
                                            onKeyDown={(event) => {
                                                // Enter goes to the next line, as in a list, and never while it is settling a conversion.
                                                if (event.key !== 'Enter' || event.nativeEvent.isComposing || event.keyCode === 229) {
                                                    return;
                                                }
                                                event.preventDefault();
                                                if (index === options.length - 1) {
                                                    add();
                                                } else {
                                                    focusLine(index + 1);
                                                }
                                            }}
                                        />
                                    ))}
                                    <div className="col-span-full row-start-(--line) -ml-5 flex flex-wrap" style={{ '--line': options.length + 1 } as CSSProperties}>
                                        {options.length < POLL_LIMITS.maxOptions && (
                                            <Button variant="link" onClick={add}>
                                                {t('Add a choice')}
                                            </Button>
                                        )}
                                        <Button variant="link" onClick={writeAsText}>
                                            {t('Write them all at once')}
                                        </Button>
                                    </div>
                                    {options.length > POLL_LIMITS.minOptions &&
                                        options.map((option, index) => (
                                            <Tip key={option.key} label={t('Remove choice :number', { number: index + 1 })}>
                                                <Button variant="ghost" size="icon" tone="muted" className="col-start-2 row-start-(--line) ml-1" style={{ '--line': index + 1 } as CSSProperties} onClick={() => setOptions(options.filter((other) => other !== option))}>
                                                    <X className="size-4" aria-hidden />
                                                </Button>
                                            </Tip>
                                        ))}
                                </div>
                            )}
                        </div>
                    </fieldset>
                    <CheckboxField label={t('People can choose more than one')} checked={multiple} onChange={(event) => setMultiple(event.target.checked)} />
                    <div>
                        <CheckboxField label={t('Show who chose what')} checked={names} onChange={(event) => setNames(event.target.checked)} />
                        <p className="mt-1 pl-6 text-xs text-muted-foreground">
                            {names ? t('People are told that their names are shown before they choose.') : t('Nobody sees who chose what, not even you.')}
                            <br />
                            {t('This cannot be changed later.')}
                        </p>
                    </div>
                    <div className="space-y-2">
                        <CheckboxField label={t('Set a deadline')} checked={ends} onChange={(event) => setEnds(event.target.checked)} />
                        {ends && <Input type="datetime-local" aria-label={t('Poll deadline')} aria-describedby={zoneHint && zoneHintId} value={closesAt} onChange={(event) => setClosesAt(event.target.value)} />}
                        {ends && zoneHint && (
                            <p id={zoneHintId} className="text-xs text-muted-foreground">
                                {zoneHint}
                            </p>
                        )}
                    </div>
                    {error !== null && (
                        <p id={errorId} role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" onClick={onEnd}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit">{t('Attach')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
