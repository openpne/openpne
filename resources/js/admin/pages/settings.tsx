import { useForm } from '@inertiajs/react';
import { useRef, type ReactNode } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { SettingControl, sameValue, type SettingField, type SettingValue } from '@/admin/components/setting-control';
import { useSaveKey } from '@/admin/use-save-key';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

/** App\Admin\Settings\SettingsScreen::toProps(). */
export interface SettingsProps extends ScreenProps {
    sections: {
        title: string | null;
        description: string | null;
        fields: SettingField[];
    }[];
}

/** What stands below the settings is saved on its own. Keyed on the screen, since a form keeps its values across a visit to another one. */
export default function SettingsPage(props: SettingsProps & { children?: ReactNode }) {
    return <SettingsForm key={props.url} {...props} />;
}

function SettingsForm({ title, url, note, links, sections, children }: SettingsProps & { children?: ReactNode }) {
    const t = useT();
    // Only what was changed here, so a save leaves the rest as another tab or administrator has set it since.
    const form = useForm<Record<string, SettingValue>>({});
    const formRef = useRef<HTMLFormElement>(null);
    useUnsavedGuard(Object.keys(form.data).length > 0);

    useSaveKey(formRef);

    const change = (field: SettingField, value: SettingValue) => {
        const changes = { ...form.data, [field.name]: value };
        // While a save is on its way, the stored value may be about to change under this one.
        if (!form.processing && sameValue(value, field.value)) {
            delete changes[field.name];
        }
        form.setData(changes);
    };

    const stored = Object.fromEntries(sections.flatMap((section) => section.fields).map((field) => [field.name, field.value]));
    const isOff = (name: string) => (form.data[name] ?? stored[name]) === false;

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} note={note} links={links} />
            <form
                ref={formRef}
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!form.processing) {
                        const sent = form.data;
                        form.put(url, {
                            // A saved page starts from its top again, where it says so.
                            preserveScroll: 'errors',
                            // What was changed after the save left is still to be saved.
                            onSuccess: () =>
                                form.setData((data) =>
                                    Object.fromEntries(Object.entries(data).filter(([name, value]) => sent[name] === undefined || !sameValue(value, sent[name]))),
                                ),
                        });
                    }
                }}
            >
                {sections.map((section, index) => (
                    <Panel key={section.title ?? index}>
                        <div className="space-y-6">
                            {(section.title || section.description) && (
                                <div className="space-y-1">
                                    {section.title && (
                                        <Heading as="h2" variant="section">
                                            {section.title}
                                        </Heading>
                                    )}
                                    {section.description && <p className="text-sm text-muted-foreground">{section.description}</p>}
                                </div>
                            )}
                            {section.fields.map((field) => (
                                <SettingControl
                                    key={field.name}
                                    field={field}
                                    value={form.data[field.name] ?? field.value}
                                    error={form.errors[field.name]}
                                    disabled={field.partOf !== null && isOff(field.partOf)}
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
            {children}
        </div>
    );
}
