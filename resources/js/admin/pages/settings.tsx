import { Head, useForm } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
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
    // Only what was changed here, so a save leaves the rest as another tab or administrator has set it since.
    const form = useForm<Record<string, SettingValue>>({});
    const formRef = useRef<HTMLFormElement>(null);
    useUnsavedGuard(Object.keys(form.data).length > 0);

    useEffect(() => {
        const save = (event: KeyboardEvent) => {
            if ((event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey && event.key.toLowerCase() === 's') {
                event.preventDefault();
                formRef.current?.requestSubmit();
            }
        };
        window.addEventListener('keydown', save);

        return () => window.removeEventListener('keydown', save);
    }, []);

    const change = (field: SettingField, value: SettingValue) => {
        const changes = { ...form.data, [field.name]: value };
        if (String(value) === String(field.value)) {
            delete changes[field.name];
        }
        form.setData(changes);
    };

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
                ref={formRef}
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!form.processing) {
                        // A saved page starts from its top again, where it says so.
                        form.put(url, { preserveScroll: 'errors', onSuccess: () => form.setData({}) });
                    }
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
                                    onChange={(value) => change(field, value)}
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
