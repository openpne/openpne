import { useForm } from '@inertiajs/react';
import { useCroppedPick } from '@/components/cropped-pick';
import { SingleImageInput } from '@/components/single-image-input';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { headingVariants } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { HEADER_CROP } from '@/lib/image-crop';

/** The header image's own forms, posting to `action` (POST to set, DELETE to remove) apart from any save form on the page. */
export function CoverImageSection({ cover, action }: { cover: { thumbnailUrl: string } | null; action: string }) {
    const t = useT();
    const upload = useForm<{ cover_image: File | null }>({ cover_image: null });
    const image = useCroppedPick(upload.data.cover_image, (file) => upload.setData('cover_image', file), HEADER_CROP, { send: true });
    const remove = useForm({});

    return (
        <Panel bodyClassName="space-y-4">
            <h2 className={headingVariants({ variant: 'section' })}>{t('Header image')}</h2>
            {cover ? (
                <img src={cover.thumbnailUrl} alt={t('Header image')} className="aspect-[3/1] w-full rounded-md object-cover" />
            ) : (
                <p className="text-sm text-muted-foreground">{t('No header image set.')}</p>
            )}

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    const form = e.currentTarget;
                    upload.post(action, {
                        preserveScroll: true,
                        onSuccess: () => {
                            upload.reset();
                            form.reset();
                        },
                    });
                }}
                className="space-y-3"
            >
                <Field label={t('Choose a header image')} htmlFor="cover_image" error={upload.errors.cover_image}>
                    <SingleImageInput id="cover_image" name="cover_image" picked={image} required />
                </Field>
                <Button type="submit" loading={upload.processing}>
                    {t('Upload')}
                </Button>
            </form>

            {cover && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        remove.delete(action, { preserveScroll: true });
                    }}
                >
                    <button
                        type="submit"
                        disabled={remove.processing}
                        className="rounded-md text-sm text-destructive outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                    >
                        {t('Remove')}
                    </button>
                </form>
            )}
        </Panel>
    );
}
