import SettingsPage, { type SettingsProps } from '@/admin/pages/settings';
import { Field } from '@/components/ui/field';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

/** App\Admin\Settings\Screens\DesignSettings */
export default function DesignSettingsPage({ previousHtml, ...settings }: SettingsProps & { previousHtml: { label: string; html: string }[] }) {
    const t = useT();

    return (
        <SettingsPage {...settings}>
            {previousHtml.length > 0 && (
                <Panel>
                    <details>
                        <summary className="min-h-11 cursor-pointer content-center text-sm focus-visible:outline-2 focus-visible:outline-ring">
                            {t('Previous HTML')}
                        </summary>
                        <div className="space-y-6">
                            <p className="text-sm text-muted-foreground">{t('HTML stored before this site used Markdown. It is not shown on the site.')}</p>
                            {previousHtml.map(({ label, html }) => (
                                <Field key={label} label={label}>
                                    <Textarea rows={4} value={html} readOnly />
                                </Field>
                            ))}
                        </div>
                    </details>
                </Panel>
            )}
        </SettingsPage>
    );
}
