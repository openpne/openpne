import { useForm, usePage } from '@inertiajs/react';
import { Passkeys } from '@laravel/passkeys';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { flushSync } from 'react-dom';
import { REAUTH_DATA, ReauthFields } from '@/components/reauth-fields';
import { RECOVERY_CODES_PAGE, RecoveryCodesNotice } from '@/components/recovery-codes-notice';
import { SettingsSubpage } from '@/components/settings-subpage';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { FormActions, FormSection } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { recoveryCodesLeftPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';

interface Props {
    hasTotp: boolean;
    hasPasskey: boolean;
    count: number;
    arrivedFrom: 'passkey' | 'mfa' | null;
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
function FreshCodes({ codes, hasTotp, hasPasskey, arrivedFrom }: Omit<Props, 'count'> & { codes: string[] }) {
    const t = useT();
    const savePrompt =
        hasTotp && hasPasskey
            ? t('Save them somewhere safe now — each can be used once to sign in if you can use neither your passkey nor your authenticator app.')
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
                <ActionLink href={back.href}>{back.label}</ActionLink>
            </FormActions>
        </section>
    );
}

function MakeCodes({ hasTotp, count, arrivedFrom }: Pick<Props, 'hasTotp' | 'count' | 'arrivedFrom'>) {
    const t = useT();
    const form = useForm(REAUTH_DATA);
    const first = count === 0;

    return (
        <FormSection
            title={first ? t('Create recovery codes') : t('Create new recovery codes')}
            description={first ? undefined : t('Creating new codes stops every current one from working.')}
        >
            <form
                onSubmit={(e: FormEvent<HTMLFormElement>) => {
                    e.preventDefault();
                    form.post('/member/config/mfa/recovery-codes');
                }}
                className="space-y-4"
            >
                <ReauthFields
                    idPrefix="recovery_codes"
                    purpose="mfa-recovery-codes"
                    data={form.data}
                    errors={form.errors}
                    onChange={form.setData}
                    onResetSecondFactor={() => form.resetAndClearErrors('code', 'recovery_code')}
                    onProved={() => form.clearErrors('current_password')}
                    allowRecoveryCode={false}
                    codeBesidePasskey={hasTotp}
                    passkeyOnly={!hasTotp}
                    // Fortify refuses the code that just confirmed the factor until its time step passes.
                    codeHelp={arrivedFrom === 'mfa' ? t('Enter the next code your authenticator app shows.') : undefined}
                />
                {(hasTotp || Passkeys.isSupported()) && (
                    <FormActions>
                        <Button type="submit" variant={first ? 'default' : 'outline'} loading={form.processing}>
                            {first ? t('Create codes') : t('Create new codes')}
                        </Button>
                    </FormActions>
                )}
            </form>
        </FormSection>
    );
}

export default function ConfigRecoveryCodes({ hasTotp, hasPasskey, count, arrivedFrom }: Props) {
    const t = useT();
    const codes = useOnceShownCodes();

    if (!hasTotp && !hasPasskey) {
        return (
            <SettingsSubpage title={t('Recovery codes')}>
                <div className="space-y-4">
                    <p className="text-sm text-foreground">{t('Recovery codes come with a passkey or an authenticator app. Set one up first.')}</p>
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
                <FreshCodes codes={codes} hasTotp={hasTotp} hasPasskey={hasPasskey} arrivedFrom={arrivedFrom} />
            ) : (
                <div className="space-y-6">
                    <div className="space-y-3">
                        <p className="flex flex-col gap-0.5">
                            <span className="text-sm text-muted-foreground">{t('Usable codes')}</span>
                            <span className="text-xl text-foreground">{count > 0 ? recoveryCodesLeftPhrase(t, count) : t('None')}</span>
                        </p>
                        {count === 0 && (
                            <RecoveryCodesNotice message={t('You have no usable recovery codes. Create some in case you can no longer use your passkey or authenticator app.')} />
                        )}
                        <p className="text-sm text-muted-foreground">
                            {t('Use one with your password when you cannot use your passkey or authenticator app. Each code works once.')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('In case you lose a device, set up a passkey or an authenticator app on another device too, and keep your recovery codes somewhere safe.')}
                        </p>
                    </div>
                    <div className="border-t border-border pt-5">
                        <MakeCodes hasTotp={hasTotp} count={count} arrivedFrom={arrivedFrom} />
                    </div>
                </div>
            )}
        </SettingsSubpage>
    );
}
