import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { PictureField, usePicture } from '@/admin/components/picture-field';
import { Toggle } from '@/admin/components/toggle';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Items\SiteStickers */
interface Props extends ItemFormProps<{ image: File | null; name: string; is_enabled: boolean }> {
    picture: string | null;
}

export default function StickerFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const picture = usePicture(form.values.image, props.picture);

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    {picture && <img src={picture} alt={t('Preview')} className="size-40 object-contain" />}
                    <PictureField
                        help={
                            props.isNew
                                ? t('A square of about 640 pixels with a clear background works best.')
                                : t('Upload a new image to replace the current one. Messages already sent show the new one too.')
                        }
                        error={form.errors.image}
                        required={props.isNew}
                        value={form.values.image}
                        onChange={(image) => form.change({ image })}
                    />
                    <Field
                        label={t('Name')}
                        help={t('Shown in notifications, search results and wherever the picture cannot be shown.')}
                        error={form.errors.name}
                        required
                    >
                        <Input {...form.field('name')} />
                    </Field>
                    <Toggle label={t('Members can choose it')} on={form.values.is_enabled} onChange={(is_enabled) => form.change({ is_enabled })} />
                </div>
            </Panel>
        </ItemForm>
    );
}
