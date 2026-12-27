import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { WritingBack } from '@/components/compose/writing-back';
import { CurrentImagesField } from '@/components/current-images-field';
import { ImagesField } from '@/components/images-field';
import { Avatar } from '@/components/avatar';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { onLeaving } from '@/lib/use-submit-hold';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';
import type { MessageDraftForm } from './types';

interface EditProps extends PageProps {
    draft: MessageDraftForm;
}

export default function MessageEdit() {
    const t = useT();
    const { draft } = usePage<EditProps>().props;

    const begun = {
        subject: draft.subject,
        body: draft.body,
        remove_images: [] as number[],
        images: [] as File[],
        action: 'send',
    };
    const form = useForm(begun);
    useUnsavedGuard(form.isDirty);
    const writing = useKeptWriting(`/message/edit/${draft.id}`, begun, form.data, form.isDirty, form.setData);
    const [active, setActive] = useState<'send' | 'draft' | null>(null);
    // This form is sent by its buttons' own clicks, which the hold on a submit does not see.
    const [shrinking, setShrinking] = useState(false);
    const [held, setHeld] = useState<'send' | 'draft' | null>(null);

    const submit = (action: 'send' | 'draft') => {
        if (shrinking) {
            setHeld(action);

            return;
        }
        setActive(action);
        form.transform((data) => ({ ...data, action }));
        form.post(`/message/edit/${draft.id}`, { forceFormData: true, onFinish: () => setActive(null) });
    };

    const toggleRemove = (id: number, checked: boolean) => {
        form.setData('remove_images', checked ? [...form.data.remove_images, id] : form.data.remove_images.filter((x) => x !== id));
    };

    const incomplete = form.data.subject.trim() === '' || form.data.body.trim() === '';

    // Made again from the render that holds the shrunk files.
    const latest = useRef(submit);
    latest.current = submit;
    useEffect(() => {
        if (held !== null && !shrinking) {
            setHeld(null);
            if (!incomplete) {
                latest.current(held);
            }
        }
    }, [held, shrinking, incomplete]);
    useEffect(() => onLeaving(() => setHeld(null)), []);

    return (
        <>
            <Head title={t('Edit draft')} />

            {/* Deliberately not external submitters: this form has no native submit path, and a
                submit button before it in tree order would become the default one and make Enter in
                the subject field send or save. */}
            <ComposeSheetAction>
                <Button
                    variant="secondary"
                    size="sm"
                    onClick={() => submit('draft')}
                    loading={active === 'draft' || held === 'draft'}
                    disabled={form.processing || incomplete}
                >
                    {t('Save as draft')}
                </Button>
                <Button size="sm" onClick={() => submit('send')} loading={active === 'send' || held === 'send'} disabled={form.processing || incomplete}>
                    {t('Send')}
                </Button>
            </ComposeSheetAction>

            <Heading variant="pageCompose">{t('Edit draft')}</Heading>

            <Panel variant="sheet">
                <form id={COMPOSE_FORM_ID} onSubmit={(e) => e.preventDefault()} className="space-y-4">
                    <WritingBack of={writing} />
                    {draft.recipient && (
                        <div className="flex items-center gap-2 text-sm">
                            <span className="text-muted-foreground">{t('Recipient')}</span>
                            <Avatar id={draft.recipient.id} name={draft.recipient.name} src={draft.recipient.imageUrl} color={draft.recipient.avatarColor} isAi={draft.recipient.isAi} size="sm" decorative />
                            <Link href={`/member/${draft.recipient.id}`} className="text-link hover:underline">
                                {draft.recipient.name}
                            </Link>
                            <AiChip isAi={draft.recipient.isAi} />
                        </div>
                    )}

                    <Field label={t('Subject')} htmlFor="message_subject" error={form.errors.subject}>
                        <Input
                            id="message_subject"
                            type="text"
                            required
                            value={form.data.subject}
                            onChange={(e) => form.setData('subject', e.target.value)}
                        />
                    </Field>

                    <Field label={t('Body')} htmlFor="message_body" error={form.errors.body}>
                        <Textarea
                            id="message_body"
                            required
                            rows={8}
                            value={form.data.body}
                            onChange={(e) => form.setData('body', e.target.value)}
                        />
                    </Field>

                    <CurrentImagesField images={draft.images} files={draft.files} removedIds={form.data.remove_images} onToggle={toggleRemove} />

                    <ImagesField id="message_images" label={t('Add attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} onBusy={setShrinking} />

                    <FormActions className="max-lg:hidden">
                        <SubmitKeyTip>
                            <Button data-submit-key onClick={() => submit('send')} loading={active === 'send' || held === 'send'} disabled={form.processing || incomplete}>
                                {t('Send')}
                            </Button>
                        </SubmitKeyTip>
                        <Button
                            variant="secondary"
                            onClick={() => submit('draft')}
                            loading={active === 'draft' || held === 'draft'}
                            disabled={form.processing || incomplete}
                        >
                            {t('Save as draft')}
                        </Button>
                    </FormActions>
                </form>
            </Panel>
        </>
    );
}
