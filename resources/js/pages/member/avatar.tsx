import { Head, useForm, usePage } from '@inertiajs/react';
import { ColorSwatch } from '@/components/color-swatch';
import { CoverImageSection } from '@/components/cover-image-section';
import { InitialBadge } from '@/components/initial-badge';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import {  } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useCroppedPick } from '@/components/cropped-pick';
import { SingleImageInput } from '@/components/single-image-input';
import { useT } from '@/lib/i18n';
import { AVATAR_CROP } from '@/lib/image-crop';
import type { AuthUser, PageProps } from '@/types';

interface AvatarImage {
    url: string; // full bytes (FilePolicy-gated)
    thumbnailUrl: string; // 180×180 square preview
}

interface BadgeColorOption {
    value: string; // the AvatarColor slug the POST expects — never post the hex
    hex: string;
    label: string; // translation key (swatch aria-label)
}

// The route is auth-gated, so narrow `auth.user` away from PageProps' nullable shape.
type AvatarProps = PageProps & {
    auth: { user: AuthUser };
    avatar: AvatarImage | null;
    cover: { thumbnailUrl: string } | null;
    badgeColor: { value: string | null; options: BadgeColorOption[] };
};

export default function MemberAvatar() {
    const t = useT();
    const { avatar, cover, auth, badgeColor } = usePage<AvatarProps>().props;

    const upload = useForm<{ image: File | null }>({ image: null });
    const image = useCroppedPick(upload.data.image, (file) => upload.setData('image', file), AVATAR_CROP, { send: true });
    const remove = useForm({});
    // Picking a swatch only updates the previews; the choice persists on the explicit save below.
    const color = useForm<{ avatar_color: string | null }>({ avatar_color: badgeColor.value });

    const tentativeHex = badgeColor.options.find((o) => o.value === color.data.avatar_color)?.hex ?? null;

    return (
        <>
            <Head title={t('Profile and header images')} />
            <Heading variant="page">{t('Profile and header images')}</Heading>

            <Panel title={t('Profile image')} bodyClassName="space-y-4">
                {avatar ? (
                    <img src={avatar.thumbnailUrl} alt={t('Profile image')} className="size-32 rounded-full object-cover" />
                ) : (
                    // Preview the badge others see, so the caption is not the only answer to "what shows now?".
                    <div className="space-y-2">
                        <InitialBadge
                            role="img"
                            aria-label={auth.user.name}
                            name={auth.user.name}
                            color={tentativeHex}
                            className="size-32 rounded-full text-4xl"
                        />
                        <p className="text-sm text-muted-foreground">{t('No profile image set.')}</p>
                    </div>
                )}

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        const form = e.currentTarget;
                        upload.post('/member/avatar', {
                            onSuccess: () => {
                                upload.reset();
                                // The browser owns a file input's value, so the name it shows outlives the form state.
                                form.reset();
                            },
                        });
                    }}
                    className="space-y-3"
                >
                    <Field label={t('Choose Image')} htmlFor="avatar_image" error={upload.errors.image}>
                        <SingleImageInput id="avatar_image" name="image" picked={image} required />
                    </Field>
                    <Button type="submit" loading={upload.processing}>
                        {t('Upload')}
                    </Button>
                </form>

                {avatar && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            remove.delete('/member/avatar', { preserveScroll: true });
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

            <CoverImageSection cover={cover} action="/member/cover" />

            <Panel title={t('Badge color')}>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        color.post('/member/avatar/color', {
                            preserveScroll: true,
                            // Rebase so the save button disarms until the member picks something new.
                            onSuccess: () => color.setDefaults(),
                        });
                    }}
                >
                    <fieldset aria-label={t('Badge color')} className="space-y-3">
                        <p className="text-sm text-muted-foreground">{t('Shown in place of your photo when no profile image is set.')}</p>

                        {/* The badge as others would see it with the tentative color — visible even
                            while a photo hides the page-top preview. */}
                        <InitialBadge aria-hidden name={auth.user.name} color={tentativeHex} className="size-12 rounded-full text-base" />

                        {/* The default fills the light-gray cell, so the grid is exactly 9 families ×
                            2 tiers, which the column-major flow turns into one column per family. */}
                        <div className="grid w-fit grid-cols-6 gap-3 sm:grid-cols-none sm:grid-flow-col sm:grid-rows-2" role="presentation">
                            <ColorSwatch
                                name="avatar_color"
                                checked={color.data.avatar_color === null}
                                onSelect={() => color.setData('avatar_color', null)}
                                ariaLabel={t('None (gray)')}
                                hex={null}
                            />
                            {badgeColor.options.map((option) => (
                                <ColorSwatch
                                name="avatar_color"
                                    key={option.value}
                                    checked={color.data.avatar_color === option.value}
                                    onSelect={() => color.setData('avatar_color', option.value)}
                                    ariaLabel={t(option.label)}
                                    hex={option.hex}
                                />
                            ))}
                        </div>
                        {color.errors.avatar_color && <p className="text-sm text-destructive">{color.errors.avatar_color}</p>}

                        <Button type="submit" disabled={!color.isDirty} loading={color.processing}>
                            {t('Save')}
                        </Button>
                    </fieldset>
                </form>
            </Panel>
        </>
    );
}
