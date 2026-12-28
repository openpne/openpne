import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { ProfileFieldInput, profileFieldError } from '@/pages/member/profile-field-input';
import type { ProfileFormField } from '@/pages/member/types';

type Values = Record<string, string | string[]>;

/** App\Admin\Members\MemberFieldsForm::props() */
interface Props extends ItemFormProps<Values> {
    fields: ProfileFormField[];
    /** Who sees each item, by its id. */
    audiences: Record<number, string>;
    member: { id: number; email: string | null; loginId: string | null };
}

export default function MemberFieldsPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const { member } = props;

    return (
        <ItemForm page={props} form={form}>
            <p className="text-sm break-words text-muted-foreground">
                ID: {member.id}
                {member.email !== null && ` / ${member.email}`}
                {member.loginId !== null && ` / ${t('Login ID')}: ${member.loginId}`}
            </p>
            <Panel>
                <div className="space-y-6">
                    <p className="text-sm text-muted-foreground">
                        {t('Who sees each item stays as the member chose. The member is told in their notifications which items were changed.')}
                    </p>
                    <Field label={t('%nickname%')} error={form.errors.name} required>
                        <Input maxLength={255} autoComplete="off" {...form.field('name')} />
                    </Field>
                    {props.fields.map((field) => (
                        <ProfileFieldInput
                            key={field.id}
                            forAdmin
                            field={field}
                            value={form.values[`field_${field.id}`] ?? ''}
                            onChange={(next) => form.change({ [`field_${field.id}`]: next })}
                            error={profileFieldError(form.errors, `field_${field.id}`)}
                            labelRight={<span className="text-xs text-muted-foreground">{t('Seen by: :audience', { audience: props.audiences[field.id] ?? '' })}</span>}
                        />
                    ))}
                </div>
            </Panel>
        </ItemForm>
    );
}
