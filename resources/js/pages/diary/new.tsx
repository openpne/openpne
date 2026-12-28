import { Head, useForm, usePage } from '@inertiajs/react';
import { BodyField } from '@/components/compose/body-field';
import { WritingBack } from '@/components/compose/writing-back';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { initialComposeFormat, type ComposeEditorPreference } from '@/components/compose/editor-mode';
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
import { spent } from '@/lib/spent-page';
import { quotedBody } from '@/lib/quote';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PollDraft } from '@/lib/polls/types';
import { KeptAttachments, useKeptFiles } from '@/pages/group/talk/keep/kept-attachments';
import { KeptNote } from '@/pages/group/talk/keep/kept-note';
import { useKept } from '@/pages/group/talk/keep/use-kept';
import type { VisibilityOption } from './types';

export default function DiaryNew({
    defaultVisibility,
    visibilityOptions,
    composeEditor,
}: {
    defaultVisibility: string;
    visibilityOptions: VisibilityOption[];
    composeEditor: ComposeEditorPreference;
}) {
    const t = useT();
    const quoted = quotedBody(usePage().url);
    const format = initialComposeFormat(composeEditor, undefined);
    const { kept, body: keptBody } = useKept('diary', format);
    const keptFiles = useKeptFiles(kept);
    const begun = {
        title: '',
        body: keptBody || quoted,
        visibility: defaultVisibility,
        images: [] as File[],
        poll: null as PollDraft | null,
        ...(format === undefined ? {} : { format }),
    };
    const { data, setData, post, errors, processing } = useForm(begun);
    const unsaved = data.title !== '' || data.body !== quoted || data.images.length > 0 || data.poll !== null;
    useUnsavedGuard(unsaved);
    // What was said in a talk is not left behind on a shared computer (keep/kept.ts).
    const writing = useKeptWriting(kept === null ? `/diary/create${quoted}` : null, begun, data, unsaved, (kept) => setData(withOfferedVisibility(kept, visibilityOptions, defaultVisibility)), 'new');

    return (
        <>
            <Head title={t('Write a %diary%')} />
            <ComposeSheetAction>
                <Button type="submit" form={COMPOSE_FORM_ID} size="sm" loading={processing} disabled={data.poll === null && data.body.trim() === ''}>
                    {t('Post')}
                </Button>
            </ComposeSheetAction>
            <Heading variant="pageCompose">{t('Write a %diary%')}</Heading>

            <Panel overflow="visible" variant="sheet">
                <form
                    id={COMPOSE_FORM_ID}
                    onKeyDown={enterGoesOn}
                    onSubmit={(e) => {
                        e.preventDefault();
                        // No forceFormData — a fileless save posts JSON, keeping LF byte-stable
                        // (multipart normalizes LF to CRLF); Inertia auto-switches when a File is
                        // attached.
                        post('/diary/create', spent());
                    }}
                    className="space-y-4"
                >
                    {kept !== null && <KeptNote kept={kept} />}
                    <WritingBack of={writing} />
                    <Field label={t('Title (optional)')} htmlFor="diary_title" error={errors.title}>
                        <Input id="diary_title" type="text" autoFocus={!hasCoarsePointer()} value={data.title} onChange={(e) => setData('title', e.target.value)} />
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

                    {keptFiles.items.length > 0 && <KeptAttachments kept={keptFiles} files={data.images} onChange={(files) => setData('images', files)} />}

                    <ImagesField shownElsewhere={keptFiles.has} id="diary_images" label={t('Attachments')} files={data.images} onChange={(files) => setData('images', files)} errors={errors} />

                    <PollField draft={data.poll} onChange={(poll) => setData('poll', poll)} errors={errors} />

                    {/* The sheet header carries this action below lg (ComposeSheetAction above). */}
                    <SubmitKeyTip>
                        <Button type="submit" className="max-lg:hidden" loading={processing} disabled={data.poll === null && data.body.trim() === ''}>
                            {t('Post')}
                        </Button>
                    </SubmitKeyTip>
                </form>
            </Panel>
        </>
    );
}
