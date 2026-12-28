import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { BodyField } from '@/components/compose/body-field';
import { WritingBack } from '@/components/compose/writing-back';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { initialComposeFormat, type ComposeEditorPreference, type RecordFormat } from '@/components/compose/editor-mode';
import { CurrentImagesField } from '@/components/current-images-field';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { Button, buttonVariants } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { enterGoesOn } from '@/lib/enter-goes-on';
import { useT } from '@/lib/i18n';
import { spent } from '@/lib/spent-page';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PollDraft } from '@/lib/polls/types';
import type { PageProps } from '@/types';
import { KeptAttachments, useKeptFiles } from '@/pages/group/talk/keep/kept-attachments';
import { KeptNote } from '@/pages/group/talk/keep/kept-note';
import { useKept } from '@/pages/group/talk/keep/use-kept';
import type { CommunitySummary, TopicDetail } from '@/pages/community/types';

interface EditProps extends PageProps {
    group: CommunitySummary;
    topic: TopicDetail | null; // null = create mode
    composeEditor: ComposeEditorPreference;
}

export default function GroupTopicEdit() {
    const t = useT();
    const { group, topic, composeEditor, enabledFeatures } = usePage<EditProps>().props;
    const isEdit = topic !== null;
    // op3 is a migration-only format with no author-facing editor: initialComposeFormat returns
    // undefined so `format` is omitted from the form, and the update preserves the stored format.
    const recordFormat = topic?.format as RecordFormat | undefined;
    const format = initialComposeFormat(composeEditor, recordFormat);

    const { kept, body: keptBody } = useKept('topic', format, isEdit ? null : group.id);
    const keptFiles = useKeptFiles(kept);

    const begun = {
        name: topic?.name ?? '',
        body: topic?.body ?? keptBody,
        images: [] as File[],
        poll: null as PollDraft | null,
        remove_images: [] as number[],
        ...(kept === null ? {} : { talk_from: kept.fromId, talk_to: kept.toId }),
        ...(format === undefined ? {} : { format }),
    };
    const form = useForm(begun);
    const unsaved = isEdit ? form.isDirty : form.data.name !== '' || form.data.body !== '' || form.data.images.length > 0 || form.data.poll !== null;
    useUnsavedGuard(unsaved);
    const url = isEdit ? `/topics/${topic.id}/edit` : `/groups/${group.id}/topics`;
    // What was said in a talk is not left behind on a shared computer (keep/kept.ts).
    const writing = useKeptWriting(kept === null ? url : null, begun, form.data, unsaved, form.setData, isEdit ? 'edited' : 'new');

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // No forceFormData — a fileless save posts JSON, keeping LF byte-stable
        // (multipart normalizes LF to CRLF); Inertia auto-switches when a File is attached.
        form.post(url, isEdit ? {} : spent());
    };

    const toggleRemove = (imageId: number, remove: boolean) => {
        form.setData('remove_images', remove ? [...form.data.remove_images, imageId] : form.data.remove_images.filter((id) => id !== imageId));
    };

    const title = isEdit ? t('Edit %topic%') : t('Create a %topic%');

    return (
        <>
            <Head title={`${title} - ${group.name}`} />
            <ComposeSheetAction>
                <Button
                    type="submit"
                    form={COMPOSE_FORM_ID}
                    size="sm"
                    loading={form.processing}
                    disabled={form.data.name.trim() === '' || (form.data.poll === null && form.data.body.trim() === '')}
                >
                    {isEdit ? t('Save') : t('Post')}
                </Button>
            </ComposeSheetAction>
            <Heading variant="pageCompose">{title}</Heading>

            <Panel overflow="visible" variant="sheet">
                <form id={COMPOSE_FORM_ID} onSubmit={submit} onKeyDown={enterGoesOn} className="space-y-4">
                    {kept !== null && <KeptNote kept={kept} />}
                    <WritingBack of={writing} />
                    {!isEdit && kept === null && enabledFeatures.groupTalk && (
                        <Link href={`/groups/${group.id}/talk?keep=1`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                            <CONTENT_KINDS.talk.icon className="size-4 shrink-0" aria-hidden />
                            {t('Choose from the talk')}
                        </Link>
                    )}
                    <Field label={t('Title')} htmlFor="name" error={form.errors.name}>
                        <Input id="name" type="text" autoFocus={!isEdit && !hasCoarsePointer()} required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    </Field>

                    <BodyField
                        key={writing.replaced}
                        id="body"
                        label={t('Body')}
                        value={form.data.body}
                        onChange={(body) => form.setData('body', body)}
                        error={form.errors.body}
                        rows={10}
                        required={form.data.poll === null}
                        format={form.data.format}
                        onFormatChange={(format) => form.setData('format', format)}
                        editorPreference={composeEditor}
                        attachmentsId="images"
                        recordFormat={recordFormat}
                    />

                    <CurrentImagesField images={topic?.images ?? []} files={topic?.files ?? []} removedIds={form.data.remove_images} onToggle={toggleRemove} />

                    {keptFiles.items.length > 0 && <KeptAttachments kept={keptFiles} files={form.data.images} onChange={(files) => form.setData('images', files)} />}

                    <ImagesField shownElsewhere={keptFiles.has} id="images" label={t('Add attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} />

                    {!topic?.poll && <PollField draft={form.data.poll} onChange={(poll) => form.setData('poll', poll)} errors={form.errors} />}

                    {/* The sheet header carries this action below lg (ComposeSheetAction above). */}
                    <SubmitKeyTip>
                        <Button
                            type="submit"
                            className="max-lg:hidden"
                            loading={form.processing}
                            disabled={form.data.name.trim() === '' || (form.data.poll === null && form.data.body.trim() === '')}
                        >
                            {isEdit ? t('Save') : t('Post')}
                        </Button>
                    </SubmitKeyTip>
                </form>
            </Panel>
        </>
    );
}
