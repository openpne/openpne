import { Head, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useMemo, useState } from 'react';
import { BodyField } from '@/components/compose/body-field';
import { WritingBack } from '@/components/compose/writing-back';
import { COMPOSE_FORM_ID, ComposeSheetAction } from '@/components/compose/compose-sheet-action';
import { initialComposeFormat, type ComposeEditorPreference, type RecordFormat } from '@/components/compose/editor-mode';
import { CurrentImagesField } from '@/components/current-images-field';
import type { GridImage } from '@/components/image-grid';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { useSiteZoneHint } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { SlotsField, type SlotDraft } from '@/pages/group/event/slots-field';
import { enterGoesOn } from '@/lib/enter-goes-on';
import { useT } from '@/lib/i18n';
import { spent } from '@/lib/spent-page';
import { hasCoarsePointer } from '@/lib/use-coarse-pointer';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PollDraft } from '@/lib/polls/types';
import type { PageProps } from '@/types';
import type { CommunitySummary } from '@/pages/community/types';

interface EditEvent {
    id: number;
    name: string;
    body: string;
    format: string; // BodyFormat: 'plain' | 'op3' | 'markdown'
    openDate: string; // Y-m-d
    openTime: string | null; // H:i
    openDateComment: string;
    area: string;
    applicationDeadline: string | null; // Y-m-d
    capacity: number | null;
    acceptsWaiting: boolean;
    slots: { id: number | null; name: string; capacity: number | null }[];
    images: GridImage[];
    participantCount: number;
    hasPoll: boolean;
    files: { id: number; name: string; sizeLabel: string }[];
}

interface EditProps extends PageProps {
    group: CommunitySummary;
    event: EditEvent | null; // null = create mode
    copyOf: EditEvent | null; // create mode only: the earlier event the new one starts from
    composeEditor: ComposeEditorPreference;
}

export default function GroupEventEdit() {
    const t = useT();
    const page = usePage<EditProps>();
    const { group, event, copyOf, composeEditor } = page.props;
    const isEdit = event !== null;
    const start = event ?? copyOf;
    // From the calendar's open day.
    const [askedDay] = useState(() => /[?&]open_date=(\d{4}-\d{2}-\d{2})(?:&|$)/.exec(page.url)?.[1] ?? '');
    // op3 is a migration-only format with no author-facing editor: initialComposeFormat returns
    // undefined so `format` is omitted from the form, and the update preserves the stored format.
    const recordFormat = start?.format as RecordFormat | undefined;
    const format = initialComposeFormat(composeEditor, recordFormat);

    const begun = {
        name: start?.name ?? '',
        body: start?.body ?? '',
        open_date: start?.openDate ?? askedDay,
        open_time: start?.openTime ?? '',
        open_date_comment: start?.openDateComment ?? '',
        area: start?.area ?? '',
        application_deadline: start?.applicationDeadline ?? '',
        capacity: start?.capacity != null ? String(start.capacity) : '',
        slots: (start?.slots ?? []).map((slot): SlotDraft => ({ ...slot, capacity: slot.capacity === null ? '' : String(slot.capacity) })),
        accepts_waiting: start?.acceptsWaiting ?? true,
        images: [] as File[],
        poll: null as PollDraft | null,
        remove_images: [] as number[],
        ...(format === undefined ? {} : { format }),
    };
    const form = useForm(begun);
    const zoneHint = useSiteZoneHint(form.data.open_date && form.data.open_time ? `${form.data.open_date}T${form.data.open_time}` : '');
    // Picking the input method for a new event is a setting, not writing.
    const unsaved = start !== null ? form.isDirty : Object.entries(form.data).some(([field, value]) => field !== 'format' && field !== 'accepts_waiting' && !(field === 'open_date' && value === askedDay) && value !== null && (typeof value !== 'string' && !Array.isArray(value) ? true : value.length > 0));
    useUnsavedGuard(unsaved);
    const url = isEdit ? `/events/${event.id}/edit` : `/groups/${group.id}/events`;
    // The day that the address gave is not the member's writing: it follows the day the form is opened for.
    const written = useMemo(() => (askedDay !== '' && form.data.open_date === askedDay ? { ...form.data, open_date: undefined } : form.data), [form.data, askedDay]);
    const writing = useKeptWriting<Omit<typeof begun, 'open_date'> & { open_date?: string }>(
        copyOf === null ? url : `${url}?copy=${copyOf.id}`,
        begun,
        written,
        unsaved,
        (kept) => form.setData({ ...kept, open_date: kept.open_date ?? form.data.open_date }),
        isEdit ? 'edited' : 'new',
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // With a file attached an empty list would not be sent, and the event would keep its slots.
        const withSlots = <T extends { slots: SlotDraft[] }>(data: T) => ({ ...data, slots: data.slots.length === 0 ? null : data.slots });
        form.transform(withSlots);
        if (copyOf !== null) {
            const kept = [...copyOf.images, ...copyOf.files].map(({ id }) => id).filter((id) => !form.data.remove_images.includes(id));
            // An op3 body has no editor, so the form holds no format for it; a new event has none stored to fall back on.
            form.transform((data) => ({ ...withSlots(data), ...(format === undefined ? { format: copyOf.format } : {}), copy_of: copyOf.id, copy_images: kept }));
        }
        // No forceFormData — a fileless save posts JSON, keeping LF byte-stable
        // (multipart normalizes LF to CRLF); Inertia auto-switches when a File is attached.
        form.post(url, isEdit ? {} : spent());
    };

    const toggleRemove = (imageId: number, remove: boolean) => {
        form.setData('remove_images', remove ? [...form.data.remove_images, imageId] : form.data.remove_images.filter((id) => id !== imageId));
    };

    const title = isEdit ? t('Edit event') : t('Create an event');

    return (
        <>
            <Head title={`${title} - ${group.name}`} />
            <ComposeSheetAction>
                <Button
                    type="submit"
                    form={COMPOSE_FORM_ID}
                    size="sm"
                    loading={form.processing}
                    disabled={form.data.name.trim() === '' || (form.data.poll === null && form.data.body.trim() === '') || form.data.area.trim() === ''}
                >
                    {isEdit ? t('Save') : t('Post')}
                </Button>
            </ComposeSheetAction>
            <Heading variant="pageCompose">{title}</Heading>

            <Panel overflow="visible" variant="sheet">
                <form id={COMPOSE_FORM_ID} onSubmit={submit} onKeyDown={enterGoesOn} className="space-y-4">
                    <WritingBack of={writing} />
                    <Field label={t('Title')} htmlFor="name" error={form.errors.name}>
                        <Input id="name" type="text" autoFocus={!isEdit && !hasCoarsePointer()} required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    </Field>

                    <div className="flex flex-wrap gap-4">
                        <Field label={t('Open date')} htmlFor="open_date" error={form.errors.open_date} className="min-w-0 flex-1 basis-41">
                            <Input id="open_date" type="date" required value={form.data.open_date} onChange={(e) => form.setData('open_date', e.target.value)} />
                        </Field>

                        <Field label={t('Start time (optional)')} htmlFor="open_time" help={zoneHint} error={form.errors.open_time} className="min-w-0 flex-1 basis-33">
                            <Input id="open_time" type="time" emptiable={t('Start time (optional)')} value={form.data.open_time} onChange={(e) => form.setData('open_time', e.target.value)} />
                        </Field>
                    </div>

                    <Field label={t('Note on the date (optional)')} htmlFor="open_date_comment">
                        <Input id="open_date_comment" type="text" value={form.data.open_date_comment} onChange={(e) => form.setData('open_date_comment', e.target.value)} />
                    </Field>

                    <Field label={t('Area')} htmlFor="area" error={form.errors.area}>
                        <Input id="area" type="text" required value={form.data.area} onChange={(e) => form.setData('area', e.target.value)} />
                    </Field>

                    <Field label={t('Application deadline (optional)')} htmlFor="application_deadline" error={form.errors.application_deadline}>
                        <Input id="application_deadline" type="date" emptiable={t('Application deadline (optional)')} value={form.data.application_deadline} onChange={(e) => form.setData('application_deadline', e.target.value)} />
                    </Field>

                    {form.data.slots.length === 0 && <Field label={t('Capacity (optional)')} htmlFor="capacity" error={form.errors.capacity}>
                        <Input id="capacity" type="number" min={0} className="w-32" value={form.data.capacity} onChange={(e) => form.setData('capacity', e.target.value)} />
                    </Field>}

                    <SlotsField slots={form.data.slots} onChange={(slots) => form.setData('slots', slots)} errors={form.errors} someoneIsIn={isEdit && event.slots.length === 0 && event.participantCount > 0} />

                    {(form.data.slots.length === 0 ? form.data.capacity !== '' : form.data.slots.some(({ capacity }) => capacity !== '')) && (
                        <div className="flex items-start gap-3">
                            <Checkbox id="accepts_waiting" checked={form.data.accepts_waiting} aria-describedby="accepts_waiting_help" onChange={(e) => form.setData('accepts_waiting', e.target.checked)} className="mt-0.5" />
                            <div className="text-sm">
                                <label htmlFor="accepts_waiting">{t('Let members wait for a place when it is full')}</label>
                                <p id="accepts_waiting_help" className="text-xs text-muted-foreground">
                                    {t('A place that opens goes to the first in turn, who takes part at once.')}
                                    {isEdit && event.acceptsWaiting && !form.data.accepts_waiting && ` ${t('Those waiting already keep their turn.')}`}
                                </p>
                            </div>
                        </div>
                    )}

                    <BodyField
                        key={writing.replaced}
                        id="body"
                        label={t('Body')}
                        value={form.data.body}
                        onChange={(body) => form.setData('body', body)}
                        error={form.errors.body}
                        rows={8}
                        required={form.data.poll === null}
                        format={form.data.format}
                        onFormatChange={(format) => form.setData('format', format)}
                        editorPreference={composeEditor}
                        attachmentsId="images"
                        recordFormat={recordFormat}
                    />

                    <CurrentImagesField images={start?.images ?? []} files={start?.files ?? []} removedIds={form.data.remove_images} onToggle={toggleRemove} copied={copyOf !== null} />

                    <ImagesField id="images" label={t('Add attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} />

                    {!event?.hasPoll && <PollField draft={form.data.poll} onChange={(poll) => form.setData('poll', poll)} errors={form.errors} />}

                    {/* The sheet header carries this action below lg (ComposeSheetAction above). */}
                    <SubmitKeyTip>
                        <Button
                            type="submit"
                            className="max-lg:hidden"
                            loading={form.processing}
                            disabled={form.data.name.trim() === '' || (form.data.poll === null && form.data.body.trim() === '') || form.data.area.trim() === ''}
                        >
                            {isEdit ? t('Save') : t('Post')}
                        </Button>
                    </SubmitKeyTip>
                </form>
            </Panel>
        </>
    );
}
