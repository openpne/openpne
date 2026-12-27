import { useForm } from '@inertiajs/react';
import { type FormEvent, type RefObject, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle, focusDialogOnTouch } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    submitLabel: string;
    url: string;
    data?: Record<string, number>;
    /** Where the focus goes once the request is sent and what asked is gone. */
    focusAfter?: RefObject<HTMLElement | null>;
}

/** Sends a request with its optional note; a refused request keeps the dialog open with what was written. */
export function RequestNoteDialog({ open, onOpenChange, title, description, submitLabel, url, data = {}, focusAfter }: Props) {
    const t = useT();
    const form = useForm({ note: '' });
    const [refusal, setRefusal] = useState<string | null>(null);

    const dirty = form.data.note !== '';
    useUnsavedGuard(open && dirty);

    function setOpen(next: boolean) {
        if (!next) {
            setRefusal(null);
            form.clearErrors();
        }
        onOpenChange(next);
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        setRefusal(null);
        form.transform((fields) => ({ ...data, ...fields }));
        form.post(url, {
            preserveScroll: true,
            // A refused request comes back here with a flash error; the dialog stays open so the draft survives.
            preserveState: true,
            onSuccess: (page) => {
                const error = (page.props as { flash?: { error?: string | null } }).flash?.error ?? null;
                if (error) {
                    setRefusal(error);

                    return;
                }
                form.setData('note', '');
                setOpen(false);
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent
                closeLabel={t('Close')}
                onOpenAutoFocus={focusDialogOnTouch}
                focusAfter={focusAfter}
                // As in edit-body-dialog.tsx: only Cancel and the close button give up what was written.
                onInteractOutside={(event) => dirty && event.preventDefault()}
                onEscapeKeyDown={(event) => dirty && event.preventDefault()}
            >
                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-2 pr-8">
                        <DialogTitle asChild>
                            <Heading as="h2" variant="section">
                                {title}
                            </Heading>
                        </DialogTitle>
                        {description && (
                            <DialogDescription asChild>
                                <p className="text-sm text-muted-foreground">{description}</p>
                            </DialogDescription>
                        )}
                    </div>
                    {refusal && (
                        <p className="text-sm text-destructive" role="alert">
                            {refusal}
                        </p>
                    )}
                    <Field label={t('Short note (optional)')} error={form.errors.note}>
                        <Textarea rows={4} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                    </Field>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={() => setOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            {submitLabel}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
