import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Toggle } from '@/admin/components/toggle';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Items\GroupCategories */
export default function GroupCategoryFormPage(props: ItemFormProps<{ name: string; is_allow_member_group: boolean }>) {
    const t = useT();
    const form = useItemForm(props);

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    <Field label={t('Name')} error={form.errors.name} required>
                        <Input {...form.field('name')} />
                    </Field>
                    <Toggle
                        label={t('Members can create %communities% in this category')}
                        on={form.values.is_allow_member_group}
                        onChange={(is_allow_member_group) => form.change({ is_allow_member_group })}
                    />
                </div>
            </Panel>
        </ItemForm>
    );
}
