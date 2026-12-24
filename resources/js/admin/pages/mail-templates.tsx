import { Link, router } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { useState } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { Mark } from '@/admin/pages/items';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Mail\MailTemplateSettings::listProps() */
interface Props extends ScreenProps {
    /** The reader's own; blank where they have none. */
    testAddress: string;
    templates: { key: string; url: string; name: string; kind: string; stopped: boolean; customized: boolean }[];
}

export default function MailTemplatesPage({ title, url, note, links, testAddress, templates }: Props) {
    const t = useT();
    const confirm = useConfirm();
    const [sending, setSending] = useState(false);
    /** The rows are links under the dialog's Send: the second click of a double click would leave the page. */
    const [locked, setLocked] = useState(false);

    const sendTest = async () => {
        setLocked(true);
        if (await confirm({ title: t('Send a test mail'), description: t('It goes to your own address, :email.', { email: testAddress }), confirmLabel: t('Send') })) {
            router.post(`${url}/test`, {}, { onStart: () => setSending(true), onFinish: () => setSending(false) });
        }
        window.setTimeout(() => setLocked(false), 500);
    };

    return (
        <div className="max-w-4xl space-y-4">
            <ScreenHead title={title} note={note} links={links}>
                {testAddress !== '' && (
                    <Button variant="outline" size="sm" loading={sending} onClick={() => void sendTest()}>
                        <Send className="size-4" aria-hidden />
                        {t('Send a test mail')}
                    </Button>
                )}
            </ScreenHead>
            <Panel flush>
                <ul inert={locked} className="divide-y divide-border text-sm">
                    {templates.map((template) => (
                        <li key={template.key} className="relative px-4 py-3 hover:bg-muted">
                            <Link
                                href={template.url}
                                className="break-words after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-ring"
                            >
                                {template.name}
                            </Link>
                            <span className="ml-2 inline-flex flex-wrap gap-1 align-middle">
                                {template.stopped && <Mark className="bg-destructive/15">{t('Stopped')}</Mark>}
                                {template.customized && <Mark className="bg-muted">{t('Customized')}</Mark>}
                            </span>
                            <p className="text-xs text-muted-foreground">{template.kind}</p>
                        </li>
                    ))}
                </ul>
            </Panel>
        </div>
    );
}
