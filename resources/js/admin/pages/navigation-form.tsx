import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Items\Navigations */
interface Props extends ItemFormProps<{ type: string; uri: string; caption_ja: string; caption_en: string }> {
    types: { value: string; label: string }[];
}

export default function NavigationFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    <Field label={t('Type')} error={form.errors.type} required>
                        <Select {...form.field('type')}>
                            {form.values.type === '' && <option value="">{t('Select an option')}</option>}
                            {props.types.map((type) => (
                                <option key={type.value} value={type.value}>
                                    {type.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <Field
                        label={t('Link URL')}
                        help={t(
                            'An internal path starting with / (e.g. /member/search) or an http(s):// URL. In member/%community% items, :id is replaced with the member or %community% id.',
                        )}
                        error={form.errors.uri}
                        required
                    >
                        <Input maxLength={2048} {...form.field('uri')} />
                    </Field>
                    <Field label={t('Caption (Japanese)')} error={form.errors.caption_ja} required>
                        <Input maxLength={255} {...form.field('caption_ja')} />
                    </Field>
                    <Field label={t('Caption (English)')} error={form.errors.caption_en}>
                        <Input maxLength={255} {...form.field('caption_en')} />
                    </Field>
                </div>
            </Panel>
        </ItemForm>
    );
}
