import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioCard } from '@/components/ui/radio-card';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

interface Option {
    value: string;
    label: string;
}

interface Values {
    name: string;
    description: string;
    group_category_id: string;
    register_policy: string;
    topic_read_access: string;
    topic_post_authority: string;
}

/** App\Admin\Groups\GroupListScreen::editProps() */
interface Props extends ItemFormProps<Values> {
    categories: Option[];
    policies: Option[];
    readAccess: Option[];
    postAuthority: Option[];
}

export default function GroupFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const { values, errors } = form;

    const choice = (name: 'register_policy' | 'topic_read_access' | 'topic_post_authority', label: string, options: Option[]) => (
        <div className="space-y-2">
            <p className="text-sm" aria-hidden>
                {label}
            </p>
            <RadioCardGroup legend={label} error={errors[name]}>
                {options.map((option) => (
                    <RadioCard
                        key={option.value}
                        name={name}
                        value={option.value}
                        label={option.label}
                        checked={values[name] === option.value}
                        onChange={() => form.change({ [name]: option.value })}
                    />
                ))}
            </RadioCardGroup>
        </div>
    );

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    <Field label={t('Name')} error={errors.name} required>
                        <Input maxLength={64} {...form.field('name')} />
                    </Field>
                    <Field label={t('Description')} error={errors.description}>
                        <Textarea rows={6} {...form.field('description')} />
                    </Field>
                    <Field label={t('Category')} error={errors.group_category_id}>
                        <Select {...form.field('group_category_id')}>
                            <option value="">{t('None')}</option>
                            {props.categories.map((category) => (
                                <option key={category.value} value={category.value}>
                                    {category.label}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    {choice('register_policy', t('Join policy'), props.policies)}
                    {choice('topic_read_access', t('%Topic% read access'), props.readAccess)}
                    {choice('topic_post_authority', t('%Topic% post authority'), props.postAuthority)}
                </div>
            </Panel>
        </ItemForm>
    );
}
