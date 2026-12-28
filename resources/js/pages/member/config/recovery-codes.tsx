import { usePage } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { flushSync } from 'react-dom';
import { ReauthDialog } from '@/components/reauth-dialog';
import { RECOVERY_CODES_PAGE, RecoveryCodesNotice } from '@/components/recovery-codes-notice';
import { SettingsSubpage } from '@/components/settings-subpage';
import { ActionLink } from '@/components/ui/action-link';
import { Button, buttonVariants } from '@/components/ui/button';
import { FormActions, FormSection } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { recoveryCodesLeftPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';
import type { ReauthState } from '@/lib/reauth-methods';

interface Props {
    hasTotp: boolean;
    hasPasskey: boolean;
    count: number;
    arrivedFrom: 'passkey' | 'mfa' | null;
    panelUrl: string | null;
    reauth: ReauthState;
}

/**
 * The codes arrive as page flash, which Inertia keeps out of history; the copy held here is dropped
 * when the bfcache stores or restores the page, before the revalidating reload has answered.
 */
function useOnceShownCodes(): string[] | null {
    const flashed = usePage().flash.recoveryCodes;
    const [codes, setCodes] = useState<string[] | null>(() => (Array.isArray(flashed) ? (flashed as string[]) : null));

    // Creating codes redirects back with this state kept, so the flash arrives after mount and a flash-less update keeps the shown set.
    useEffect(() => {
        if (Array.isArray(flashed)) {
            setCodes(flashed as string[]);
        }
    }, [flashed]);

    useEffect(() => wipeOnPageCache(window, () => flushSync(() => setCodes(null))), []);

    return codes;
}

/** Shown on the one render the codes exist, so it reads as a moment to act on rather than page furniture. */
function FreshCodes({ codes, hasTotp, hasPasskey, arrivedFrom, panelUrl }: Omit<Props, 'count' | 'reauth'> & { codes: string[] }) {
    const t = useT();
    const savePrompt =
        hasTotp && hasPasskey
            ? t('Save them somewhere safe now — each can be used once to sign in if you cannot use your two-factor authentication.')
            : hasPasskey
              ? t('Save them somewhere safe now — each can be used once to sign in if you cannot use your passkey.')
              : t('Save them somewhere safe now — each can be used once to sign in if you lose your authenticator.');
    const back =
        arrivedFrom === 'passkey'
            ? { href: '/member/config/passkeys', label: t('Back to passkeys') }
            : arrivedFrom === 'mfa'
              ? { href: '/member/config/mfa', label: t('Back to the authenticator app') }
              : { href: RECOVERY_CODES_PAGE, label: t('Done') };

    return (
        <section className="space-y-3">
            <Heading as="h2" variant="section">
                {t('New recovery codes')}
            </Heading>
            <p className="flex items-start gap-1.5 text-sm text-foreground">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                {t('These codes are shown only this once.')}
            </p>
            <p className="text-sm text-muted-foreground">{savePrompt}</p>
            <ul data-recovery-codes className="grid grid-cols-1 gap-1 rounded-md border-2 border-dashed border-foreground/30 p-4 sm:grid-cols-2">
                {codes.map((code) => (
                    <li key={code}>
                        <code className="text-sm">{code}</code>
                    </li>
                ))}
            </ul>
            <FormActions>
                {panelUrl !== null && (
                    <a href={panelUrl} className={buttonVariants()}>
                        {t('Open the admin panel')}
                    </a>
                )}
                <ActionLink href={back.href} variant={panelUrl === null ? 'default' : 'outline'}>
                    {back.label}
                </ActionLink>
            </FormActions>
        </section>
    );
}

function MakeCodes({ count, arrivedFrom, reauth }: Pick<Props, 'count' | 'arrivedFrom' | 'reauth'>) {
    const t = useT();
    const [checking, setChecking] = useState(false);
    const first = count === 0;

    return (
        <FormSection
            title={first ? t('Create recovery codes') : t('Create new recovery codes')}
            description={first ? undefined : t('Creating new codes stops every current one from working.')}
        >
            <FormActions>
                <Button variant={first ? 'default' : 'outline'} onClick={() => setChecking(true)}>
                    {first ? t('Create codes') : t('Create new codes')}
                </Button>
            </FormActions>
            <ReauthDialog
                open={checking}
                onOpenChange={setChecking}
                purpose="mfa-recovery-codes"
                lead={t('You are creating recovery codes.')}
                state={reauth}
                action={{ url: '/member/config/mfa/recovery-codes', method: 'post' }}
                // Fortify refuses the code that just confirmed the factor until its time step passes.
                codeHelp={arrivedFrom === 'mfa' ? t('Enter the next code your authenticator app shows.') : undefined}
            />
        </FormSection>
    );
}

export default function ConfigRecoveryCodes({ hasTotp, hasPasskey, count, arrivedFrom, panelUrl, reauth }: Props) {
    const t = useT();
    const codes = useOnceShownCodes();

    if (!hasTotp && !hasPasskey) {
        return (
            <SettingsSubpage title={t('Recovery codes')}>
                <div className="space-y-4">
                    <p className="text-sm text-foreground">{t('Recovery codes come with two-factor authentication. Set it up first.')}</p>
                    <FormActions>
                        <ActionLink href="/member/config/passkeys" variant="outline">
                            {t('Passkeys')}
                        </ActionLink>
                        <ActionLink href="/member/config/mfa" variant="outline">
                            {t('Authenticator app')}
                        </ActionLink>
                    </FormActions>
                </div>
            </SettingsSubpage>
        );
    }

    return (
        <SettingsSubpage title={t('Recovery codes')}>
            {codes ? (
                <FreshCodes codes={codes} hasTotp={hasTotp} hasPasskey={hasPasskey} arrivedFrom={arrivedFrom} panelUrl={panelUrl} />
            ) : (
                <div className="space-y-6">
                    <div className="space-y-3">
                        <p className="flex flex-col gap-0.5">
                            <span className="text-sm text-muted-foreground">{t('Usable codes')}</span>
                            <span className="text-xl text-foreground">{count > 0 ? recoveryCodesLeftPhrase(t, count) : t('None')}</span>
                        </p>
                        {count === 0 && (
                            <RecoveryCodesNotice message={t('You have no usable recovery codes. Create some in case you can no longer use your two-factor authentication.')} />
                        )}
                        <p className="text-sm text-muted-foreground">
                            {reauth.password ? t('Use one with your password when you cannot use your two-factor authentication. Each code works once.') : t('Use one when you cannot use your two-factor authentication. Each code works once.')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('In case you lose a device, set up two-factor authentication on another device too, and keep your recovery codes somewhere safe.')}
                        </p>
                    </div>
                    <div className="border-t border-border pt-5">
                        <MakeCodes count={count} arrivedFrom={arrivedFrom} reauth={reauth} />
                    </div>
                </div>
            )}
        </SettingsSubpage>
    );
}
