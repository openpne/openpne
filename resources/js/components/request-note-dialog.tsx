import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    submitLabel: string;
    url: string;
    /** Sent beside the note, such as the nominee's id. */
    data?: Record<string, number>;
}

/** Sends a request with its optional note; a refused note keeps the dialog open with what was written. */
export function RequestNoteDialog({ open, onOpenChange, title, description, submitLabel, url, data = {} }: Props) {
    const t = useT();
    const form = useForm({ note: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((fields) => ({ ...data, ...fields }));
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onOpenChange(false);
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent closeLabel={t('Close')}>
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
                    <Field label={t('Short note (optional)')} error={form.errors.note}>
                        <Textarea rows={4} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                    </Field>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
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
