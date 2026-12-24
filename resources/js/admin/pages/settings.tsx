import { Head, useForm } from '@inertiajs/react';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { SettingControl, type SettingField, type SettingValue } from '@/admin/components/setting-control';
import { Button, buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

/** App\Admin\Settings\SettingsScreen::toProps(). */
interface Props {
    title: string;
    url: string;
    links: ScreenRow[];
    sections: {
        title: string | null;
        description: string | null;
        fields: SettingField[];
    }[];
}

/** Keyed on the screen, since a form keeps its values across a visit to another one. */
export default function SettingsPage(props: Props) {
    return <SettingsForm key={props.url} {...props} />;
}

function SettingsForm({ title, url, links, sections }: Props) {
    const t = useT();
    const form = useForm<Record<string, SettingValue>>(
        Object.fromEntries(sections.flatMap((section) => section.fields).map((field) => [field.name, field.value])),
    );
    useUnsavedGuard(form.isDirty);

    return (
        <div className="max-w-3xl space-y-4">
            <Head title={title} />
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Heading>{title}</Heading>
                {links.map((screen) => (
                    <ScreenLink key={screen.url} screen={screen} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                        {screen.label}
                    </ScreenLink>
                ))}
            </div>
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(url, {
                        preserveScroll: true,
                        onSuccess: () => form.setDefaults(),
                    });
                }}
            >
                {sections.map((section, index) => (
                    <Panel key={section.title ?? index}>
                        <div className="space-y-6">
                            {section.title && (
                                <div className="space-y-1">
                                    <Heading as="h2" variant="section">
                                        {section.title}
                                    </Heading>
                                    {section.description && <p className="text-sm text-muted-foreground">{section.description}</p>}
                                </div>
                            )}
                            {section.fields.map((field) => (
                                <SettingControl
                                    key={field.name}
                                    field={field}
                                    value={form.data[field.name] ?? field.value}
                                    error={form.errors[field.name]}
                                    onChange={(value) => form.setData(field.name, value)}
                                />
                            ))}
                        </div>
                    </Panel>
                ))}
                <Button type="submit" loading={form.processing}>
                    {t('Save')}
                </Button>
            </form>
        </div>
    );
}
