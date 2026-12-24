import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { useShrunkPick } from '@/components/images-field';
import { SingleImageInput } from '@/components/single-image-input';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Items\BannerImages */
interface Props extends ItemFormProps<{ image: File | null; url: string; name: string }> {
    image: string | null;
    dimensions: string | null;
}

export default function BannerImageFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const picked = useShrunkPick(form.values.image, (image) => form.change({ image }));

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    {!props.isNew && (
                        <div className="space-y-2 text-sm">
                            <p>{t('Current image')}</p>
                            {props.image && <img src={props.image} alt={props.itemName} className="max-h-72 max-w-full" />}
                            <p className="text-xs text-muted-foreground">{props.dimensions ?? '—'}</p>
                        </div>
                    )}
                    <Field
                        label={t('Image')}
                        htmlFor="banner-image"
                        help={props.isNew ? undefined : t('Upload a new image to replace the current one.')}
                        error={form.errors.image}
                        required={props.isNew}
                    >
                        <SingleImageInput id="banner-image" picked={picked} />
                    </Field>
                    <Field label={t('Link URL')} error={form.errors.url}>
                        <Input {...form.field('url')} />
                    </Field>
                    <Field label={t('Label')} error={form.errors.name}>
                        <Input maxLength={64} {...form.field('name')} />
                    </Field>
                </div>
            </Panel>
        </ItemForm>
    );
}
