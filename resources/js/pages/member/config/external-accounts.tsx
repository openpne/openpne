import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ReauthDialog } from '@/components/reauth-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

interface Row {
    /** Null where the site no longer offers the provider and only the account is left. */
    provider: string | null;
    name: string;
    account: { id: number; label: string | null; connectedAt: string; lastUsedAt: string | null; onlyWayIn?: boolean } | null;
}

interface Props {
    rows: Row[];
    /** After a helper's reset, when the ways into the account stay as they are. */
    held: boolean;
    reauth: ReauthState;
}

function AccountRow({ row, held, reauth }: { row: Row; held: boolean; reauth: ReauthState }) {
    const t = useT();
    const { externalOnly } = usePage<PageProps>().props;
    const { absolute } = useDateFormat();
    const [checking, setChecking] = useState(false);
    const { account, name } = row;

    return (
        <li className="space-y-3 py-4 first:pt-0 last:pb-0">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div className="min-w-0 space-y-0.5">
                    <h2 className="text-base text-foreground">{name}</h2>
                    <p className="text-sm text-muted-foreground wrap-anywhere">{account === null ? t('Not connected') : (account.label ?? t('Connected'))}</p>
                    {account !== null && (
                        <p className="text-sm text-muted-foreground">
                            {t('Connected :date', { date: absolute(account.connectedAt) })}
                            {' · '}
                            {account.lastUsedAt ? t('Last used :date', { date: absolute(account.lastUsedAt) }) : t('Never used')}
                        </p>
                    )}
                </div>
                <Button
                    type="button"
                    variant={account === null ? 'default' : 'outline'}
                    size="sm"
                    disabled={held || account?.onlyWayIn}
                    aria-label={account === null ? t('Connect :name', { name }) : t('Disconnect :name', { name })}
                    onClick={() => setChecking(true)}
                >
                    {account === null ? t('Connect') : t('Disconnect')}
                </Button>
            </div>
            {account?.onlyWayIn && (
                <p className="text-sm text-muted-foreground">
                    {externalOnly ? (
                        t('This is your only way to sign in, so it cannot be removed.')
                    ) : (
                        <>
                            {t('This is your only way to sign in. Set a password first, or add another way.')}{' '}
                            <Link href="/member/config/password" className="text-link hover:underline">
                                {t('Set a password')}
                            </Link>
                        </>
                    )}
                </p>
            )}
            {account === null ? (
                <ReauthDialog
                    open={checking}
                    onOpenChange={setChecking}
                    purpose="external-account-connect"
                    subject={row.provider ?? ''}
                    lead={t('You are connecting your :name account. After this check you sign in there.', { name })}
                    state={reauth}
                    action={{ url: `/member/config/external-accounts/${row.provider}/connect`, method: 'post' }}
                />
            ) : (
                <ReauthDialog
                    open={checking}
                    onOpenChange={setChecking}
                    purpose="external-account-disconnect"
                    subject={String(account.id)}
                    lead={t('You are disconnecting your :name account. It will no longer sign you in, and your other devices are logged out.', { name })}
                    state={reauth}
                    action={{ url: `/member/config/external-accounts/${account.id}/disconnect`, method: 'post' }}
                />
            )}
        </li>
    );
}

export default function ConfigExternalAccounts({ rows, held, reauth }: Props) {
    const t = useT();

    return (
        <SettingsSubpage title={t('External accounts')}>
            <div className="space-y-6">
                <p className="text-sm text-foreground">{t('You can sign in here with an account of another service once you connect it.')}</p>
                {held && (
                    <p className="text-sm text-muted-foreground">
                        {t('Your password was set with the help of another member, so nothing can be connected or disconnected for now.')}
                    </p>
                )}
                <ul className="divide-y divide-border">
                    {rows.map((row) => (
                        <AccountRow key={`${row.provider ?? ''}|${row.account?.id ?? ''}`} row={row} held={held} reauth={reauth} />
                    ))}
                </ul>
            </div>
        </SettingsSubpage>
    );
}
