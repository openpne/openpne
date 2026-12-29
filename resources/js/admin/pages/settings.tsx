import type { ReactNode } from 'react';
import type { TextFormat } from '@/admin/components/format-choice';
import { SaveBar } from '@/admin/components/save-bar';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { SettingControl, type SettingField, type SettingValue } from '@/admin/components/setting-control';
import { type FormValue, useSettingsForm } from '@/admin/use-settings-form';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';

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

function SettingsForm({ title, url, back, note, links, sections, children }: SettingsProps & { children?: ReactNode }) {
    const fields = sections.flatMap((section) => section.fields);
    const formats = fields.flatMap((field) => (field.kind === 'textarea' && field.format ? [[field.name, field.format] as const] : []));
    const form = useSettingsForm(
        url,
        Object.fromEntries<FormValue>([...fields.map((field) => [field.name, field.value] as const), ...formats.map(([, format]) => [format.name, format.value] as const)]),
        formats.map(([name, format]) => [name, format.name]),
    );

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} back={back} note={note} links={links} />
            <form className="space-y-4" {...form.props}>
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
                            {section.fields.map((field) => {
                                const format = field.kind === 'textarea' ? field.format?.name : undefined;

                                return (
                                    <SettingControl
                                        key={field.name}
                                        field={field}
                                        value={form.valueOf(field.name) as SettingValue}
                                        error={form.errors[field.name] ?? (format && form.errors[format])}
                                        {...(format && { format: form.valueOf(format) as TextFormat, onFormat: (chosen: TextFormat) => form.change(format, chosen) })}
                                        disabled={field.partOf !== null && form.valueOf(field.partOf) === false}
                                        onChange={(value) => form.change(field.name, value)}
                                    />
                                );
                            })}
                        </div>
                    </Panel>
                ))}
                <SaveBar unsaved={form.unsaved} saving={form.saving} />
            </form>
            {children}
        </div>
    );
}
