import type { ReactNode } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { SettingControl, type SettingField, type SettingValue } from '@/admin/components/setting-control';
import { useSettingsForm } from '@/admin/use-settings-form';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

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
    const form = useSettingsForm(url, Object.fromEntries(sections.flatMap((section) => section.fields).map((field) => [field.name, field.value])));

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} note={note} links={links} />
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
                            {section.fields.map((field) => (
                                <SettingControl
                                    key={field.name}
                                    field={field}
                                    value={form.valueOf(field.name) as SettingValue}
                                    error={form.errors[field.name]}
                                    disabled={field.partOf !== null && form.valueOf(field.partOf) === false}
                                    onChange={(value) => form.change(field.name, value)}
                                />
                            ))}
                        </div>
                    </Panel>
                ))}
                <Button type="submit" loading={form.saving}>
                    {t('Save')}
                </Button>
            </form>
            {children}
        </div>
    );
}
