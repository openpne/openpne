import { usePage } from '@inertiajs/react';
import { ChartColumn, X } from 'lucide-react';
import { type FormEvent, type RefObject, useId, useRef, useState } from 'react';
import { useSiteZoneHint } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { CheckboxField, Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import { POLL_LIMITS, type PollDraft } from '@/lib/polls/types';
import { pollErrorIn, usableOptions } from '@/lib/polls/votes';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';

/** A poll for the post a form writes: a button, and the poll in its place once it is written. */
export function PollField({ draft, onChange, errors }: { draft: PollDraft | null; onChange: (draft: PollDraft | null) => void; errors: Partial<Record<string, string>> }) {
    const t = useT();
    const { enabledFeatures } = usePage<PageProps>().props;
    const [editing, setEditing] = useState(false);
    const edit = useRef<HTMLButtonElement>(null);

    // Switched off meanwhile, a poll already written still has to be seen, to be taken off.
    if (!enabledFeatures.polls && draft === null) {
        return null;
    }

    return (
        <div>
            {draft === null ? (
                <Button variant="outline" onClick={() => setEditing(true)}>
                    <ChartColumn className="size-4" aria-hidden />
                    {t('Attach a poll')}
                </Button>
            ) : (
                <AttachedPoll editButton={edit} draft={draft} error={pollErrorIn(errors)} onEdit={() => setEditing(true)} onRemove={() => onChange(null)} />
            )}
            {editing && <PollDialog draft={draft} onDone={onChange} focusAfter={edit} onClose={() => setEditing(false)} />}
        </div>
    );
}

export function AttachedPoll({ editButton, draft, error, disabled = false, onEdit, onRemove }: { editButton: RefObject<HTMLButtonElement | null>; draft: PollDraft; error: string | null; disabled?: boolean; onEdit: () => void; onRemove: () => void }) {
    const t = useT();

    return (
        <div>
            <div className="flex items-center gap-2 rounded-lg border border-border bg-muted/40 py-1 pr-1 pl-3 text-sm">
                <ChartColumn className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                <span className="min-w-0 flex-1 truncate">{draft.question}</span>
                <Button ref={editButton} variant="link" size="sm" disabled={disabled} onClick={onEdit}>
                    {t('Edit')}
                </Button>
                <Tip label={t('Take the poll off')}>
                    <Button variant="ghost" size="icon" tone="muted" className="size-9" disabled={disabled} onClick={onRemove}>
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
    );
}

export function PollDialog({ draft, focusAfter, onDone, onClose }: { draft: PollDraft | null; focusAfter: RefObject<HTMLElement | null>; onDone: (draft: PollDraft) => void; onClose: () => void }) {
    const t = useT();
    const [question, setQuestion] = useState(draft?.question ?? '');
    // Keyed by its own number, so taking a line out leaves the others' fields as they are.
    const lines = useRef(0);
    const line = (value = '') => ({ key: lines.current++, value });
    const [options, setOptions] = useState(() => (draft?.options ?? ['', '', '']).map(line));
    const [multiple, setMultiple] = useState(draft?.multiple ?? false);
    const [names, setNames] = useState(draft?.names ?? true);
    const [ends, setEnds] = useState((draft?.closes_at ?? null) !== null);
    const [closesAt, setClosesAt] = useState(draft?.closes_at ?? '');
    const [error, setError] = useState<string | null>(null);
    const list = useRef<HTMLDivElement>(null);
    const errorId = useId();
    const zoneHintId = useId();
    const zoneHint = useSiteZoneHint(closesAt);
    const written = question !== (draft?.question ?? '') || options.map((option) => option.value).join('\n') !== (draft?.options ?? ['', '', '']).join('\n');
    useUnsavedGuard(written);

    const submit = (event: FormEvent) => {
        // The dialog stands in a form of its own over the one it writes for, and React hands its submit up to that.
        event.preventDefault();
        event.stopPropagation();
        const choices = usableOptions(options.map((option) => option.value));
        if (question.trim() === '') {
            setError(t('Write a question.'));
        } else if (choices.length < POLL_LIMITS.minOptions) {
            setError(t('Write at least two different choices.'));
        } else if (ends && closesAt === '') {
            setError(t('Choose when the poll ends.'));
        } else {
            onDone({ question: question.trim(), options: choices, multiple, names, closes_at: ends ? closesAt : null });
            onClose();
        }
    };

    const add = () => setOptions((current) => (current.length < POLL_LIMITS.maxOptions ? [...current, line()] : current));

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                className="top-[calc(1rem+var(--viewport-pan,0px))] max-h-[calc(100dvh-2rem)] overflow-y-auto"
                onOpenAutoFocus={focusDialogOnTouch}
                focusAfter={focusAfter}
                // A stray press must not cost what was written; Cancel and the close button say it on purpose.
                onInteractOutside={(event) => written && event.preventDefault()}
                onEscapeKeyDown={(event) => written && event.preventDefault()}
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
                        <div ref={list} className="mt-2 space-y-2">
                            {options.map((option, index) => (
                                <div key={option.key} className="flex gap-1">
                                    <Input
                                        value={option.value}
                                        maxLength={POLL_LIMITS.label}
                                        autoComplete="off"
                                        aria-label={t('Choice :number', { number: index + 1 })}
                                        onChange={(event) => setOptions(options.map((other) => (other === option ? { ...other, value: event.target.value } : other)))}
                                        onKeyDown={(event) => {
                                            // Enter goes to the next line, as in a list, and never while it is settling a conversion.
                                            if (event.key !== 'Enter' || event.nativeEvent.isComposing || event.keyCode === 229) {
                                                return;
                                            }
                                            event.preventDefault();
                                            if (index === options.length - 1) {
                                                add();
                                            }
                                            requestAnimationFrame(() => list.current?.querySelectorAll('input')[index + 1]?.focus());
                                        }}
                                    />
                                    {options.length > POLL_LIMITS.minOptions && (
                                        <Tip label={t('Remove choice :number', { number: index + 1 })}>
                                            <Button variant="ghost" size="icon" tone="muted" onClick={() => setOptions(options.filter((other) => other !== option))}>
                                                <X className="size-4" aria-hidden />
                                            </Button>
                                        </Tip>
                                    )}
                                </div>
                            ))}
                        </div>
                        {options.length < POLL_LIMITS.maxOptions && (
                            <Button variant="link" onClick={add} className="-ml-5">
                                {t('Add a choice')}
                            </Button>
                        )}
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
                        <Button variant="secondary" onClick={onClose}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit">{t('Attach')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
