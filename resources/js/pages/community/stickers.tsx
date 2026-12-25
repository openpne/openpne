import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { useShrunkPick } from '@/components/images-field';
import { SingleImageInput } from '@/components/single-image-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { returnFocus } from '@/lib/return-focus';
import type { OfferedPicture } from '@/lib/stickers/layout';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';
import type { CommunitySummary } from './types';

interface GroupSticker extends OfferedPicture {
    isEnabled: boolean;
}

interface StickersProps extends PageProps {
    group: CommunitySummary;
    stickers: GroupSticker[];
    limit: number;
    /** In code points; no HTML maxlength counts those, so the server's answer is the one shown. */
    nameLength: number;
}

export default function CommunityStickers() {
    const t = useT();
    const { group, stickers, limit, nameLength } = usePage<StickersProps>().props;
    const url = `/groups/${group.id}/stickers`;

    return (
        <>
            <Head title={`${t('Stickers')} - ${group.name}`} />
            <Panel>
                <Heading as="h2" variant="section">
                    {t('Add a sticker')}
                </Heading>
                <p className="mt-1 text-sm text-muted-foreground">{t('Members can send these in the talk of this %community%, and nowhere else.')}</p>
                {stickers.length < limit ? (
                    <AddSticker url={url} nameLength={nameLength} />
                ) : (
                    <p className="mt-3 text-sm">{t('Up to :max stickers can be registered. Delete one to add another.', { max: limit })}</p>
                )}
            </Panel>
            {stickers.length > 0 && (
                <Panel title={t('Stickers of this %community%')} flush>
                    <List>
                        {stickers.map((sticker) => (
                            <StickerRow key={sticker.id} sticker={sticker} url={`${url}/${sticker.id}`} />
                        ))}
                    </List>
                </Panel>
            )}
        </>
    );
}

function AddSticker({ url, nameLength }: { url: string; nameLength: number }) {
    const t = useT();
    const form = useForm<{ image: File | null; name: string }>({ image: null, name: '' });
    const image = useShrunkPick(form.data.image, (file) => form.setData('image', file));
    useUnsavedGuard(form.isDirty);

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                const element = event.currentTarget;
                form.post(url, {
                    preserveScroll: true,
                    onSuccess: () => {
                        form.reset();
                        // The file input keeps its own pick.
                        element.reset();
                    },
                });
            }}
            className="mt-4 space-y-4"
        >
            <Field label={t('Image')} htmlFor="sticker-image" error={form.errors.image} help={t('A square of about 640 pixels with a clear background works best.')}>
                <SingleImageInput id="sticker-image" name="image" picked={image} required />
            </Field>
            <Field
                label={t('Name')}
                htmlFor="sticker-name"
                error={form.errors.name}
                help={t('Up to :max characters. Shown in notifications, search results and wherever the picture cannot be shown.', { max: nameLength })}
            >
                <Input id="sticker-name" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} required />
            </Field>
            <Button type="submit" loading={form.processing}>
                {t('Add')}
            </Button>
        </form>
    );
}

function StickerRow({ sticker, url }: { sticker: GroupSticker; url: string }) {
    const t = useT();
    const confirm = useConfirm();
    const renameButton = useRef<HTMLButtonElement>(null);
    const [renaming, setRenaming] = useState(false);
    const [saving, setSaving] = useState(false);
    const form = useForm({ name: sticker.name });
    const field = `sticker-${sticker.id}`;

    const stopRenaming = () => {
        setRenaming(false);
        requestAnimationFrame(() => returnFocus(renameButton.current));
    };
    const rename = (event: FormEvent) => {
        event.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: stopRenaming });
    };
    const offer = (isEnabled: boolean) =>
        router.post(url, { is_enabled: isEnabled }, { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false) });
    const remove = async () => {
        if (
            await confirm({
                title: t('Delete the sticker ":name"?', { name: sticker.name }),
                description: t('Messages already sent as it show its name instead. To keep them as they are, switch it off instead.'),
                confirmLabel: t('Delete'),
                danger: true,
            })
        ) {
            router.post(`${url}/delete`, {}, { preserveScroll: true });
        }
    };

    return (
        <ListRow className="flex-wrap">
            <img src={sticker.imageUrl} alt="" className="size-16 shrink-0 object-contain" />
            {renaming ? (
                <form onSubmit={rename} className="flex min-w-0 flex-1 basis-56 flex-wrap items-end gap-2">
                    <div className="min-w-0 flex-1 basis-40">
                        <Field label={t('Name')} htmlFor={field} error={form.errors.name}>
                            <Input id={field} value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} required autoFocus />
                        </Field>
                    </div>
                    <Button type="submit" size="sm" loading={form.processing}>
                        {t('Save')}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        onClick={() => {
                            form.reset();
                            form.clearErrors();
                            stopRenaming();
                        }}
                    >
                        {t('Cancel')}
                    </Button>
                </form>
            ) : (
                <>
                    <div className="min-w-0 flex-1 basis-40">
                        <p className="break-words">{sticker.name}</p>
                        <label className="mt-1 flex w-fit items-center gap-2 text-sm text-muted-foreground">
                            <Checkbox checked={sticker.isEnabled} disabled={saving} onChange={(event) => offer(event.target.checked)} />
                            {t('Members can choose it')}
                        </label>
                    </div>
                    <div className="flex shrink-0 gap-2">
                        <Button
                            ref={renameButton}
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => {
                                form.setData('name', sticker.name);
                                setRenaming(true);
                            }}
                        >
                            {t('Rename')}
                        </Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => void remove()}>
                            {t('Delete')}
                        </Button>
                    </div>
                </>
            )}
        </ListRow>
    );
}
