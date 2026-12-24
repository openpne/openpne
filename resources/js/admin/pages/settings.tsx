import { Head, useForm } from '@inertiajs/react';
import { SettingControl, type SettingField, type SettingValue } from '@/admin/components/setting-control';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

interface Props {
    title: string;
    screen: string;
    fields: SettingField[];
}

/** Keyed on the screen, since a form keeps its values across a visit to another one. */
export default function SettingsPage(props: Props) {
    return <SettingsForm key={props.screen} {...props} />;
}

function SettingsForm({ title, screen, fields }: Props) {
    const t = useT();
    const form = useForm<Record<string, SettingValue>>(Object.fromEntries(fields.map((field) => [field.name, field.value])));
    useUnsavedGuard(form.isDirty);

    return (
        <>
            <Head title={title} />
            <Heading>{title}</Heading>
            <form
                className="max-w-3xl"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(`/admin/next/settings/${screen}`, { preserveScroll: true, onSuccess: () => form.setDefaults() });
                }}
            >
                <Panel>
                    <div className="space-y-6">
                        {fields.map((field) => (
                            <SettingControl
                                key={field.name}
                                field={field}
                                value={form.data[field.name] ?? field.value}
                                error={form.errors[field.name]}
                                onChange={(value) => form.setData(field.name, value)}
                            />
                        ))}
                        <Button type="submit" loading={form.processing}>
                            {t('Save')}
                        </Button>
                    </div>
                </Panel>
            </form>
        </>
    );
}
