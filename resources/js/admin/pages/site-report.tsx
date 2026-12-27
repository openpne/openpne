import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { CopyButton } from '@/components/copy-button';
import { Field } from '@/components/ui/field';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

/** App\Admin\System\SiteReportScreen */
export default function SiteReportPage({ title, note, links, report }: ScreenProps & { report: string }) {
    const t = useT();

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} note={note} links={links} />
            <Panel>
                <div className="space-y-4">
                    <div className="space-y-2 text-sm">
                        <p>{t('When you ask an AI about the settings or a fault of this site, paste this report to it.')}</p>
                        <p>
                            {t('It holds versions, settings and the kinds of errors. Posts, members, addresses, passwords and the texts of settings are left out. Look through it before you paste it.')}
                        </p>
                    </div>
                    <Field label={t('Report')} htmlFor="site_report" labelRight={<CopyButton value={report} />}>
                        <Textarea id="site_report" readOnly rows={24} value={report} />
                    </Field>
                    <p className="text-sm text-muted-foreground">
                        {t('The command “php artisan openpne:report” on the server also checks the files, the backup and the site as seen from the web.')}
                    </p>
                </div>
            </Panel>
        </div>
    );
}
