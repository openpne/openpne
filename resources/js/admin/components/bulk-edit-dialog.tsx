import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import { ProfileFieldInput, profileFieldError } from '@/pages/member/profile-field-input';
import type { ProfileFormField } from '@/pages/member/types';

/** Gives one value of one item to every member chosen in the list. */
export function BulkEditDialog({ ids, fields, onClose }: { ids: number[]; fields: ProfileFormField[]; onClose: () => void }) {
    const t = useT();
    const [chosen, setChosen] = useState(fields[0]!.id);
    const field = fields.find(({ id }) => id === chosen) ?? fields[0]!;
    const key = `field_${field.id}`;
    const form = useForm<{ value: string | string[] }>({ value: field.value });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent closeLabel={t('Close')}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8">
                        {t('Change an item of the selected members')}
                    </Heading>
                </DialogTitle>
                <DialogDescription asChild>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t('All the selected members are given the same value, in place of what each has now, and are told in their notifications.')}
                    </p>
                </DialogDescription>
                <form
                    noValidate
                    className="mt-4 space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        // An option deleted meanwhile is no longer shown, so it is not sent again either.
                        form.transform(({ value }) => ({ ids, [key]: Array.isArray(value) ? value.filter((id) => field.options.some((option) => option.id === id)) : value }));
                        form.post('/admin/members/fields', { preserveScroll: true, onSuccess: onClose });
                    }}
                >
                    <Field label={t('Item to change')}>
                        <Select
                            value={String(field.id)}
                            onChange={(event) => {
                                const next = fields.find(({ id }) => String(id) === event.target.value) ?? field;
                                setChosen(next.id);
                                form.clearErrors();
                                form.setData('value', next.value);
                            }}
                        >
                            {fields.map((one) => (
                                <option key={one.id} value={one.id}>
                                    {one.caption}
                                </option>
                            ))}
                        </Select>
                    </Field>
                    <ProfileFieldInput key={field.id} forAdmin field={field} value={form.data.value} onChange={(next) => form.setData('value', next)} error={profileFieldError(form.errors, key)} />
                    {form.data.value.length === 0 && !field.is_required && <p className="text-xs text-muted-foreground">{t('Left empty, what each has now is removed.')}</p>}
                    <Button type="submit" loading={form.processing}>
                        {t('Change (members: :count)', { count: ids.length })}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
