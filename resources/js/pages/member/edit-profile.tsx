import { Head, useForm, usePage } from '@inertiajs/react';
import { Fragment } from 'react';
import { WritingBack } from '@/components/compose/writing-back';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';
import { ProfileFieldInput, profileFieldError } from './profile-field-input';
import type { ProfileForm } from './types';
import { VisibilitySelect } from './visibility-select';

interface EditProps extends PageProps {
    form: ProfileForm;
    /** The site lets administrators change what is entered here. */
    administratorsEdit: boolean;
}

const BIRTHDAY_FIELD = 'op_preset_birthday';

/**
 * The age-visibility gate (member_preferences[age_visibility]), separate from the birthday
 * field's own visibility: that one governs the month/day, this one the age derived from the year.
 */
function AgeVisibilityBlock({
    age,
    value,
    onChange,
    error,
}: {
    age: NonNullable<ProfileForm['age']>;
    value: number;
    onChange: (v: number) => void;
    error?: string;
}) {
    const t = useT();

    return (
        <div className="py-5 last:pb-0">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <label htmlFor="age_visibility" className="text-sm text-foreground">
                    {t('Who can see your age')}
                </label>
                <VisibilitySelect
                    id="age_visibility"
                    aria-describedby="age_visibility_help"
                    options={age.options}
                    value={value}
                    onChange={(e) => onChange(Number(e.target.value))}
                />
            </div>
            <p id="age_visibility_help" className="mt-1 text-xs text-muted-foreground">
                {t('Applies to the age calculated from your birthday, separately from the birthday visibility.')}
            </p>
            {error && (
                <p role="alert" className="mt-1 text-xs text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}

export default function MemberEditProfile() {
    const t = useT();
    const { form, administratorsEdit } = usePage<EditProps>().props;

    const begun = {
        name: form.name,
        profile: Object.fromEntries(form.fields.map((f) => [f.id, f.value])),
        visibility: Object.fromEntries(
            form.fields.filter((f) => f.is_edit_public_flag).map((f) => [f.id, f.visibility]),
        ),
        // Absent (undefined → not submitted) when the site has no birthday item; otherwise the value
        // shown is the value affirmed.
        age_visibility: form.age?.value,
    };
    const { data, setData, post, errors, processing, isDirty } = useForm(begun);
    useUnsavedGuard(isDirty);
    const writing = useKeptWriting('/member/edit/profile', begun, data, isDirty, setData);

    const setProfile = (id: number, value: string | string[]) =>
        setData('profile', { ...data.profile, [id]: value });
    const setVisibility = (id: number, value: number) =>
        setData('visibility', { ...data.visibility, [id]: value });

    return (
        <>
            <Head title={t('Edit Profile')} />
            <Heading variant="page">{t('Edit Profile')}</Heading>

            <Panel>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post('/member/edit/profile');
                    }}
                    className="space-y-5"
                >
                    <WritingBack of={writing} />
                    {administratorsEdit && (
                        <p className="text-sm text-muted-foreground">{t('Administrators can change your %nickname% and profile items. You are told in your notifications when they do.')}</p>
                    )}
                    {/* Hairline between field blocks so the trailing visibility control on each caption
                        row is unambiguously tied to the field it sits above (not the one below it). */}
                    <div className="divide-y divide-border">
                        <div className="pb-5">
                            <Field label={t('%nickname%')} htmlFor="member_name" required error={errors.name}>
                                <Input id="member_name" type="text" autoComplete="nickname" maxLength={255} required value={data.name} onChange={(e) => setData('name', e.target.value)} />
                            </Field>
                        </div>

                        {form.fields.map((field) => (
                            <Fragment key={field.id}>
                                <div className="py-5 last:pb-0">
                                    <ProfileFieldInput
                                        field={field}
                                        value={data.profile[field.id] ?? ''}
                                        onChange={(next) => setProfile(field.id, next)}
                                        error={profileFieldError(errors, `profile.${field.id}`)}
                                        labelRight={
                                            field.is_edit_public_flag ? (
                                                <VisibilitySelect
                                                    aria-label={`${field.caption} ${t('Visibility')}`}
                                                    options={field.visibilityOptions}
                                                    value={data.visibility[field.id]}
                                                    onChange={(e) => setVisibility(field.id, Number(e.target.value))}
                                                />
                                            ) : undefined
                                        }
                                    />
                                </div>
                                {/* The age gate sits under the birthday it derives from, so the two-gate
                                    model reads in place. */}
                                {field.name === BIRTHDAY_FIELD && form.age && (
                                    <AgeVisibilityBlock
                                        age={form.age}
                                        value={data.age_visibility ?? form.age.value}
                                        onChange={(v) => setData('age_visibility', v)}
                                        error={errors.age_visibility}
                                    />
                                )}
                            </Fragment>
                        ))}
                        {/* Fallback when the birthday item exists but is hidden from this form
                            (is_disp_config off): the age gate must stay reachable on Modern. */}
                        {form.age && !form.fields.some((f) => f.name === BIRTHDAY_FIELD) && (
                            <AgeVisibilityBlock
                                age={form.age}
                                value={data.age_visibility ?? form.age.value}
                                onChange={(v) => setData('age_visibility', v)}
                                error={errors.age_visibility}
                            />
                        )}
                    </div>

                    <Button type="submit" loading={processing}>{t('Update')}</Button>
                </form>
            </Panel>
        </>
    );
}
