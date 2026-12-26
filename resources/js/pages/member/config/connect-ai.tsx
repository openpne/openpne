import { CopyButton } from '@/components/copy-button';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

interface Props {
    /** The MCP server's, for a client that asks for nothing but it. */
    address: string;
    /** For the member to hand to the AI they use. */
    brief: string;
}

export default function ConnectAi({ address, brief }: Props) {
    const t = useT();

    return (
        <SettingsSubpage title={t('Connect your AI')}>
            <div className="space-y-6">
                <div className="space-y-2">
                    <p className="text-sm text-foreground">
                        {t('An AI that can connect to MCP servers can read what you can see on this site, and post, reply and join events for you. On the way, a page of this site opens where you choose what it may do. You can let it only read.')}
                    </p>
                    <p className="text-sm text-foreground">
                        {t('What it reads is sent to the service your AI runs on, including what other members wrote.')}
                    </p>
                </div>
                <Field
                    label={t('For your AI')}
                    htmlFor="connect_ai_brief"
                    labelRight={<CopyButton value={brief} />}
                    help={t('Paste it to the AI you use. It tells you whether it can do this, and how to set it up.')}
                >
                    <Textarea id="connect_ai_brief" readOnly rows={12} value={brief} onFocus={(e) => e.currentTarget.select()} />
                </Field>
                <Field
                    label={t('Address of the MCP server')}
                    htmlFor="connect_ai_address"
                    labelRight={<CopyButton value={address} />}
                    help={t('Enter it where your AI asks for the address of an MCP server or a connector.')}
                >
                    <Input id="connect_ai_address" readOnly value={address} onFocus={(e) => e.currentTarget.select()} />
                </Field>
                <p className="text-sm text-muted-foreground">
                    {t('Once connected, it is listed in Settings, where you can end the connection at any time.')}
                </p>
            </div>
        </SettingsSubpage>
    );
}
