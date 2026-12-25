import { type FormEvent, type ReactNode, useId, useState } from 'react';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { raiseHttpFailure } from '@/lib/http-exception';
import type { MentionEntity } from '@/lib/entity-split';
import { useT } from '@/lib/i18n';
import { fromEntities, type MentionPayloadRow, toPayload } from '@/lib/mention-draft';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

/**
 * Edits the words of a row where it stands. Mount it for one row at a time: the draft is the row's body as
 * it was then, and what arrives for the row meanwhile leaves it alone.
 */
export function EditBodyDialog({
    title,
    body,
    mentions,
    canBeEmpty = false,
    candidatesUrl,
    isTooLong,
    counter,
    onSave,
    opener,
    onClose,
}: {
    title: string;
    body: string;
    mentions: MentionEntity[];
    /** True where an attachment stands without words. */
    canBeEmpty?: boolean;
    candidatesUrl?: string;
    isTooLong?: (body: string) => boolean;
    counter?: (id: string, body: string) => ReactNode;
    /** Rejects with {@link SendFailed} when the server refuses; the draft then stays to be corrected. */
    onSave: (body: string, mentions: MentionPayloadRow[]) => Promise<void>;
    /** Where focus returns: a sheet's item that asked is gone by then, so the caller names the row. */
    opener: HTMLElement | null;
    onClose: () => void;
}) {
    const t = useT();
    const counterId = useId();
    // The field reports its value with LF newlines, and an imported body may hold CRLF.
    const [initial] = useState(() => body.replace(/\r\n?/g, '\n'));
    const [draft, setDraft] = useState(initial);
    const [draftMentions, setDraftMentions] = useState(() => fromEntities(mentions, initial));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const dirty = draft !== initial;
    useUnsavedGuard(dirty);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (saving) {
            return;
        }
        setSaving(true);
        setError(undefined);
        try {
            await onSave(draft, toPayload(draftMentions, draft));
            onClose();
        } catch (failure) {
            if (failure instanceof SendFailed && failure.loginEnded) {
                raiseHttpFailure(failure.status);
                setSaving(false);

                return;
            }
            const errors = failure instanceof SendFailed ? failure.errors : {};
            setError(errors.body ?? t('Could not save. Try again.'));
            setSaving(false);
        }
    };

    return (
        <Dialog open onOpenChange={(next) => !next && !saving && onClose()}>
            <DialogContent
                closeLabel={t('Close')}
                aria-describedby={undefined}
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    // Focus alone would leave the caret ahead of the words.
                    const field = event.currentTarget instanceof HTMLElement ? event.currentTarget.querySelector('textarea') : null;
                    field?.focus();
                    field?.setSelectionRange(field.value.length, field.value.length);
                }}
                // A stray press beside the dialog must not cost what was written; Cancel and the close button say it on purpose.
                onInteractOutside={(event) => dirty && event.preventDefault()}
                onEscapeKeyDown={(event) => {
                    // Escape also puts away the mention list, and this hears it first.
                    if (dirty || (event.target instanceof Element && event.target.hasAttribute('aria-activedescendant'))) {
                        event.preventDefault();
                    }
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    opener?.focus({ preventScroll: true });
                }}
            >
                <form onSubmit={submit} className="space-y-4">
                    <DialogTitle asChild>
                        <Heading as="h2" variant="section">
                            {title}
                        </Heading>
                    </DialogTitle>
                    <Field label={t('Body')} error={error} labelRight={counter?.(counterId, draft)}>
                        <MentionTextarea
                            rows={3}
                            autoGrow
                            aria-describedby={counter === undefined ? undefined : counterId}
                            value={draft}
                            onChange={setDraft}
                            mentions={draftMentions}
                            onMentionsChange={setDraftMentions}
                            candidatesUrl={candidatesUrl}
                            className="max-h-[40dvh] overflow-y-auto"
                        />
                    </Field>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>
                            {t('Cancel')}
                        </Button>
                        <SubmitKeyTip>
                            <Button type="submit" loading={saving} disabled={(!canBeEmpty && draft.trim() === '') || isTooLong?.(draft) === true}>
                                {t('Save')}
                            </Button>
                        </SubmitKeyTip>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
