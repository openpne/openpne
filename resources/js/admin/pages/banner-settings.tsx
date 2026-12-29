import { SaveBar } from '@/admin/components/save-bar';
import { foundPlace } from '@/admin/found-place';
import { cn } from '@/lib/utils';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useSettingsForm, type FormValue } from '@/admin/use-settings-form';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { RadioCard } from '@/components/ui/radio-card';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

interface BannerImage {
    id: number;
    name: string;
    url: string | null;
    dimensions: string | null;
}

interface Placement {
    name: string;
    label: string;
    mode: 'images' | 'html';
    images: number[];
    text: string;
    previousHtml: string;
}

/** App\Admin\Settings\Screens\BannerSettings */
interface Props extends ScreenProps {
    raw: boolean;
    images: BannerImage[];
    placements: Placement[];
}

export default function BannerSettingsPage({ title, url, back, note, links, raw, images, placements }: Props) {
    const t = useT();
    const textField = (name: string) => `${name}_${raw ? 'html' : 'markdown'}`;
    const form = useSettingsForm(
        url,
        Object.fromEntries(
            placements.flatMap(({ name, mode, images, text }): [string, FormValue][] => [
                [`${name}_mode`, mode],
                [`${name}_images`, images],
                [textField(name), text],
            ]),
        ),
    );

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} back={back} note={note} links={links} />
            <form className="space-y-4" {...form.props}>
                {placements.map(({ name, label, previousHtml }) => {
                    const mode = form.valueOf(`${name}_mode`);
                    const textError = form.errors[textField(name)];

                    return (
                        <Panel key={name}>
                            <div id={name} className={cn('space-y-6', foundPlace)}>
                                <Heading as="h2" variant="section">
                                    {label}
                                </Heading>
                                <RadioCardGroup legend={`${label}: ${t('Display mode')}`} error={form.errors[`${name}_mode`]}>
                                    <RadioCard
                                        name={`${name}_mode`}
                                        value="images"
                                        label={t('Show banner images')}
                                        description={t('Show one of the selected images at random.')}
                                        checked={mode === 'images'}
                                        onChange={() => form.change(`${name}_mode`, 'images')}
                                    />
                                    <RadioCard
                                        name={`${name}_mode`}
                                        value="html"
                                        label={raw ? t('Use custom HTML') : t('Use custom text')}
                                        description={raw ? t('Show your own HTML instead of images.') : t('Show your own text instead of images.')}
                                        checked={mode === 'html'}
                                        onChange={() => form.change(`${name}_mode`, 'html')}
                                    />
                                </RadioCardGroup>
                                {mode === 'images' && (
                                    <ImageChoice
                                        images={images}
                                        chosen={form.valueOf(`${name}_images`) as number[]}
                                        error={form.errors[`${name}_images`]}
                                        onChange={(ids) => form.change(`${name}_images`, ids)}
                                    />
                                )}
                                {/* A refused text shows also where the images were chosen after it. */}
                                {(mode === 'html' || textError) && (
                                    <Field
                                        label={raw ? t('HTML') : t('Banner text')}
                                        help={raw ? undefined : t('Markdown is available.')}
                                        error={textError}
                                    >
                                        <Textarea
                                            rows={4}
                                            value={form.valueOf(textField(name)) as string}
                                            onChange={(event) => form.change(textField(name), event.target.value)}
                                        />
                                    </Field>
                                )}
                                {mode === 'html' && previousHtml !== '' && (
                                    <Field
                                        label={t('Previous HTML')}
                                        help={t('HTML stored before this site used Markdown. It is not shown on the site.')}
                                    >
                                        <Textarea rows={4} value={previousHtml} readOnly />
                                    </Field>
                                )}
                            </div>
                        </Panel>
                    );
                })}
                <SaveBar unsaved={form.unsaved} saving={form.saving} />
            </form>
        </div>
    );
}

interface ImageChoiceProps {
    images: BannerImage[];
    chosen: number[];
    error?: string;
    onChange: (ids: number[]) => void;
}

function ImageChoice({ images, chosen, error, onChange }: ImageChoiceProps) {
    const t = useT();
    if (images.length === 0) {
        return <p className="text-sm text-muted-foreground">{t('No banner images yet. Add one first.')}</p>;
    }

    return (
        <div className="space-y-2">
            <p className="text-sm" aria-hidden>
                {t('Images shown here')}
            </p>
            <RadioCardGroup legend={t('Images shown here')} error={error}>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {images.map((image) => (
                        <label
                            key={image.id}
                            className="flex cursor-pointer flex-col gap-2 rounded-field border border-field-border p-3 text-sm has-checked:border-primary has-checked:ring-1 has-checked:ring-primary"
                        >
                            <span className="flex items-center gap-2">
                                <Checkbox
                                    checked={chosen.includes(image.id)}
                                    onChange={(event) =>
                                        onChange(
                                            images
                                                .map(({ id }) => id)
                                                .filter((id) => (id === image.id ? event.target.checked : chosen.includes(id))),
                                        )
                                    }
                                />
                                <span className="min-w-0 truncate">{image.name}</span>
                                {image.dimensions && <span className="ml-auto shrink-0 text-xs text-muted-foreground">{image.dimensions}</span>}
                            </span>
                            {image.url && <img src={image.url} alt="" loading="lazy" className="h-20 w-full object-contain" />}
                        </label>
                    ))}
                </div>
            </RadioCardGroup>
        </div>
    );
}
