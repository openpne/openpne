import { Head, useForm, usePage } from '@inertiajs/react';
import { BodyField } from '@/components/compose/body-field';
import { WritingBack } from '@/components/compose/writing-back';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { initialComposeFormat, type ComposeEditorPreference, type RecordFormat } from '@/components/compose/editor-mode';
import { CurrentImagesField } from '@/components/current-images-field';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { enterGoesOn } from '@/lib/enter-goes-on';
import { useT } from '@/lib/i18n';
import { withOfferedVisibility } from '@/lib/offered-visibility';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PollDraft } from '@/lib/polls/types';
import type { PageProps } from '@/types';
import type { DiaryDetail, VisibilityOption } from './types';

interface EditProps extends PageProps {
    diary: DiaryDetail;
    /** The entry's stored audience, which visibilityOptions always contains. */
    visibility: string;
    visibilityOptions: VisibilityOption[];
    composeEditor: ComposeEditorPreference;
}

export default function DiaryEdit() {
    const t = useT();
    const { diary, visibility, visibilityOptions, composeEditor } = usePage<EditProps>().props;
    // op3 is a migration-only format with no author-facing editor: initialComposeFormat returns
    // undefined so `format` is omitted from the form, and the update preserves the stored format.
    const recordFormat = diary.format as RecordFormat;
    const format = initialComposeFormat(composeEditor, recordFormat);
    const begun = {
        title: diary.title,
        body: diary.body,
        visibility,
        images: [] as File[],
        poll: null as PollDraft | null,
        remove_images: [] as number[],
        ...(format === undefined ? {} : { format }),
    };
    const { data, setData, post, errors, processing, isDirty } = useForm(begun);
    useUnsavedGuard(isDirty);
    const writing = useKeptWriting(`/diary/update/${diary.id}`, begun, data, isDirty, (kept) => setData(withOfferedVisibility(kept, visibilityOptions, visibility)));

    const toggleRemove = (id: number, remove: boolean) =>
        setData(
            'remove_images',
            remove ? [...data.remove_images, id] : data.remove_images.filter((x) => x !== id),
        );

    return (
        <>
            <Head title={t('Edit %diary%')} />
            <ComposeSheetAction>
                <Button type="submit" form={COMPOSE_FORM_ID} size="sm" loading={processing} disabled={data.poll === null && data.body.trim() === ''}>
                    {t('Save')}
                </Button>
            </ComposeSheetAction>
            <Heading variant="pageCompose">{t('Edit %diary%')}</Heading>

            <Panel overflow="visible" variant="sheet">
                <form
                    id={COMPOSE_FORM_ID}
                    onKeyDown={enterGoesOn}
                    onSubmit={(e) => {
                        e.preventDefault();
                        // No forceFormData — a fileless save posts JSON, keeping LF byte-stable
                        // (multipart normalizes LF to CRLF); Inertia auto-switches when a File is attached.
                        post(`/diary/update/${diary.id}`);
                    }}
                    className="space-y-4"
                >
                    <WritingBack of={writing} />
                    <Field label={t('Title (optional)')} htmlFor="diary_title" error={errors.title}>
                        <Input id="diary_title" type="text" value={data.title} onChange={(e) => setData('title', e.target.value)} />
                    </Field>

                    <BodyField
                        key={writing.replaced}
                        id="diary_body"
                        label={t('Body')}
                        value={data.body}
                        onChange={(body) => setData('body', body)}
                        error={errors.body}
                        rows={10}
                        required={data.poll === null}
                        format={data.format}
                        onFormatChange={(format) => setData('format', format)}
                        editorPreference={composeEditor}
                        attachmentsId="diary_images"
                        recordFormat={recordFormat}
                    />

                    <Field label={t('Visibility')} htmlFor="diary_visibility" error={errors.visibility}>
                        <Select id="diary_visibility" value={data.visibility} onChange={(e) => setData('visibility', e.target.value)}>
                            {visibilityOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {t(option.label)}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    <CurrentImagesField images={diary.images} files={diary.files} removedIds={data.remove_images} onToggle={toggleRemove} />

                    <ImagesField id="diary_images" label={t('Attachments')} files={data.images} onChange={(files) => setData('images', files)} errors={errors} />

                    {diary.poll === null && <PollField draft={data.poll} onChange={(poll) => setData('poll', poll)} errors={errors} />}

                    {/* The sheet header carries this action below lg (ComposeSheetAction above). */}
                    <SubmitKeyTip>
                        <Button type="submit" className="max-lg:hidden" loading={processing} disabled={data.poll === null && data.body.trim() === ''}>
                            {t('Save')}
                        </Button>
                    </SubmitKeyTip>
                </form>
            </Panel>
        </>
    );
}
