import { Head, useForm, usePage } from '@inertiajs/react';
import { useId } from 'react';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { WritingBack } from '@/components/compose/writing-back';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { useShrunkPick } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { SingleImageInput } from '@/components/single-image-input';
import { useT } from '@/lib/i18n';
import { withOfferedVisibility } from '@/lib/offered-visibility';
import { spent } from '@/lib/spent-page';
import { quotedBody } from '@/lib/quote';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { toPayload, type DraftMention } from '@/lib/mention-draft';
import type { PollDraft } from '@/lib/polls/types';
import { BodyCounter, overBodyLimit } from './body-counter';

type VisibilityOption = { value: string; label: string };

export default function TimelineNew({
    defaultVisibility,
    visibilityOptions,
}: {
    defaultVisibility: string;
    visibilityOptions: VisibilityOption[];
}) {
    const t = useT();
    const quoted = quotedBody(usePage().url);
    const counterId = useId();
    const begun = {
        body: quoted,
        visibility: defaultVisibility,
        image: null as File | null,
        mentions: [] as DraftMention[],
        poll: null as PollDraft | null,
    };
    const { data, setData, post, errors, processing, transform } = useForm(begun);
    const unsaved = data.body !== quoted || data.image !== null || data.poll !== null;
    useUnsavedGuard(unsaved);
    const writing = useKeptWriting(`/timeline/create${quoted}`, begun, data, unsaved, (kept) => setData(withOfferedVisibility(kept, visibilityOptions, defaultVisibility)), 'new');
    const tooLong = overBodyLimit(data.body);
    const image = useShrunkPick(data.image, (file) => setData('image', file));

    return (
        <>
            <Head title={t('%Post_activity%')} />
            <ComposeSheetAction>
                <Button type="submit" form={COMPOSE_FORM_ID} size="sm" loading={processing} disabled={tooLong}>
                    {t('%Post_activity%')}
                </Button>
            </ComposeSheetAction>
            <Heading variant="pageCompose">{t('%Post_activity%')}</Heading>

            {/* The mention popup hangs out of the body field's row. */}
            <Panel overflow="visible" variant="sheet">
                <form
                    id={COMPOSE_FORM_ID}
                    onSubmit={(e) => {
                        e.preventDefault();
                        // The draft tracks a mention by where it sits in the DOM value; the request
                        // carries the code-point ranges the server stores, re-read off the body
                        // going with them.
                        transform((form) => ({ ...form, mentions: toPayload(form.mentions, form.body) }));
                        // forceFormData: the upload needs a multipart body, which Inertia uses
                        // automatically once a File is present but not for an initially-null field.
                        post('/timeline/create', { ...spent(), forceFormData: true });
                    }}
                    className="space-y-4"
                >
                    <WritingBack of={writing} />
                    <Field
                        label={t('Body')}
                        htmlFor="timeline_body"
                        error={errors.body}
                        labelRight={<BodyCounter id={counterId} body={data.body} />}
                    >
                        <MentionTextarea
                            id="timeline_body"
                            autoFocus={!hasCoarsePointer()}
                            required={data.poll === null}
                            rows={4}
                            aria-describedby={counterId}
                            value={data.body}
                            onChange={(body) => setData('body', body)}
                            mentions={data.mentions}
                            onMentionsChange={(mentions) => setData('mentions', mentions)}
                        />
                    </Field>

                    <Field label={t('Visibility')} htmlFor="timeline_visibility" error={errors.visibility}>
                        <Select id="timeline_visibility" value={data.visibility} onChange={(e) => setData('visibility', e.target.value)}>
                            {visibilityOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {t(option.label)}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    <Field label={t('Attachment')} htmlFor="timeline_image" error={errors.image}>
                        <SingleImageInput id="timeline_image" picked={image} paste pictures={false} />
                    </Field>

                    <PollField draft={data.poll} onChange={(poll) => setData('poll', poll)} errors={errors} />

                    {/* The sheet header carries this action below lg (ComposeSheetAction above). */}
                    <SubmitKeyTip>
                        <Button type="submit" className="max-lg:hidden" loading={processing} disabled={tooLong}>
                            {t('%Post_activity%')}
                        </Button>
                    </SubmitKeyTip>
                </form>
            </Panel>
        </>
    );
}
