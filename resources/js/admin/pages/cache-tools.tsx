import { useForm } from '@inertiajs/react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\System\CacheTools */
export default function CacheToolsPage({ title, url, note, links }: ScreenProps) {
    const t = useT();
    const form = useForm({});

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} note={note} links={links} />
            <Panel>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(`${url}/clear`);
                    }}
                >
                    <div className="space-y-1 text-sm">
                        <p>{t('Use this if an admin change is not showing on the site.')}</p>
                        <p className="text-muted-foreground">{t('Clears what is kept to show pages faster: settings, terms, navigation, gadgets and page templates. Nothing set or written is lost.')}</p>
                    </div>
                    <Button type="submit" loading={form.processing}>
                        {t('Clear caches')}
                    </Button>
                </form>
            </Panel>
        </div>
    );
}
