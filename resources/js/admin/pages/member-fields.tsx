import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { ProfileFieldInput } from '@/pages/member/profile-field-input';
import type { ProfileFormField } from '@/pages/member/types';

type Values = Record<string, string | string[]>;

/** App\Admin\Members\MemberFieldsForm::props() */
interface Props extends ItemFormProps<Values> {
    fields: ProfileFormField[];
    audiences: Record<number, string>;
    member: { id: number; name: string; email: string | null };
}

export default function MemberFieldsPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const { member } = props;

    return (
        <ItemForm page={props} form={form}>
            <p className="text-sm text-muted-foreground">
                ID: {member.id}
                {member.email !== null && ` / ${member.email}`}
            </p>
            <Panel>
                <div className="space-y-6">
                    <p className="text-sm text-muted-foreground">
                        {props.fields.length === 0
                            ? t('No items may be edited by administrators.')
                            : t('Only the items that administrators may edit are here. Who sees each one stays as :name chose, and :name is told of a change.', {
                                  name: member.name,
                              })}
                    </p>
                    {props.fields.map((field) => (
                        <ProfileFieldInput
                            key={field.id}
                            forAdmin
                            field={field}
                            value={form.values[`field_${field.id}`] ?? ''}
                            onChange={(next) => form.change({ [`field_${field.id}`]: next })}
                            error={form.errors[`field_${field.id}`]}
                            labelRight={<span className="text-xs text-muted-foreground">{t('Seen by: :audience', { audience: props.audiences[field.id] ?? '' })}</span>}
                        />
                    ))}
                </div>
            </Panel>
        </ItemForm>
    );
}
