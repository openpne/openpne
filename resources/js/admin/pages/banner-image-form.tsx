import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { PictureField, usePicture } from '@/admin/components/picture-field';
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
    const picture = usePicture(form.values.image, props.image);

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    {picture && (
                        <div className="space-y-2">
                            <img src={picture} alt="" className="max-h-72 max-w-full" />
                            {!form.values.image && <p className="text-xs text-muted-foreground">{props.dimensions}</p>}
                        </div>
                    )}
                    <PictureField
                        help={props.isNew ? undefined : t('Upload a new image to replace the current one.')}
                        error={form.errors.image}
                        required={props.isNew}
                        value={form.values.image}
                        onChange={(image) => form.change({ image })}
                    />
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
