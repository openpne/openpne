import { Passkeys } from '@laravel/passkeys';
import { usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { OtpInput } from '@/components/ui/otp-input';
import { useT } from '@/lib/i18n';
import { PASSKEY_ROUTES, passkeyErrorKey } from '@/lib/passkeys';
import type { PageProps } from '@/types';

export interface ReauthData {
    current_password: string;
    code: string;
    recovery_code: string;
}

export const REAUTH_DATA: ReauthData = { current_password: '', code: '', recovery_code: '' };

/** The server's `ReauthPurpose` values: a passkey proof opens only the step-up it was made for. */
export type ReauthPurpose =
    | 'mfa-setup'
    | 'mfa-disable'
    | 'mfa-recovery-codes'
    | 'passkey-add'
    | 'passkey-remove'
    | 'password-change'
    | 'email-change'
    | 'withdrawal'
    | 'ai-account-delete'
    | 'ai-token'
    | 'oauth-consent'
    | 'oauth-connection-revoke'
    | 'admin-entry';

interface Props {
    /** Several of these can share a page, so every field id is prefixed. */
    idPrefix: string;
    purpose: ReauthPurpose;
    data: ReauthData;
    errors: Partial<Record<keyof ReauthData, string>>;
    onChange: (field: keyof ReauthData, value: string) => void;
    /** Clears both second-factor fields and their errors when the member switches between them. */
    onResetSecondFactor: () => void;
    /** Must clear the `current_password` error: a later one then means the server no longer holds the proof. */
    onProved: () => void;
    allowRecoveryCode?: boolean;
    /** Where the operation's own demand is a TOTP code, which stays asked for after a passkey. */
    codeBesidePasskey?: boolean;
    /** Where the password would prove only one factor, so a passkey is the whole proof and no password field is shown. */
    passkeyOnly?: boolean;
    /** For a form the browser submits itself: the fields carry their names. */
    native?: boolean;
    passwordHelp?: string;
    codeHelp?: string;
    autoFocus?: boolean;
}

export function ReauthFields({
    idPrefix,
    purpose,
    data,
    errors,
    onChange,
    onResetSecondFactor,
    onProved,
    allowRecoveryCode = true,
    codeBesidePasskey = false,
    passkeyOnly = false,
    native = false,
    passwordHelp,
    codeHelp,
    autoFocus = false,
}: Props) {
    const t = useT();
    const viewer = usePage<PageProps>().props.auth.user;
    const holdsTotp = viewer?.hasTwoFactor ?? false;
    const holdsPasskey = viewer?.hasPasskey ?? false;
    const offersPasskey = holdsPasskey && Passkeys.isSupported();
    // Without TOTP a passkey holder's second factor on the password path is a recovery code alone.
    const asksRecoveryCode = !holdsTotp && holdsPasskey && allowRecoveryCode;
    const [proving, setProving] = useState(false);
    const [proved, setProved] = useState(false);
    const [passkeyFailure, setPasskeyFailure] = useState<string | null>(null);

    const proveWithPasskey = async () => {
        setPasskeyFailure(null);
        setProving(true);
        try {
            await Passkeys.verify({
                routes: { options: `${PASSKEY_ROUTES.reauth.options}?purpose=${purpose}`, submit: PASSKEY_ROUTES.reauth.submit },
            });
        } catch (error) {
            setPasskeyFailure(t(passkeyErrorKey(error)));
            setProving(false);

            return;
        }
        // The server verifies a password whenever one is sent, so what was typed is emptied.
        onChange('current_password', '');
        if (!codeBesidePasskey) {
            onResetSecondFactor();
        }
        onProved();
        setProving(false);
        setProved(true);
    };

    // The server prefers a filled recovery code, so only the shown field is ever populated.
    const [useRecovery, setUseRecovery] = useState(false);

    // The proof lasts two minutes and one request.
    if (proved && !errors.current_password) {
        return (
            <>
                <p className="text-sm" role="status">
                    {t('Confirmed with your passkey. Please finish within two minutes.')}
                </p>
                {codeBesidePasskey && holdsTotp && (
                    <Field
                        label={t('Authenticator app code')}
                        htmlFor={`${idPrefix}_code`}
                        help={codeHelp ?? t('Enter the six-digit code shown in your authenticator app.')}
                        error={errors.code}
                    >
                        <OtpInput label={t('Authenticator app code')} value={data.code} onChange={(code) => onChange('code', code)} />
                        {native && <input type="hidden" name="code" value={data.code} />}
                    </Field>
                )}
            </>
        );
    }

    if (passkeyOnly) {
        if (!Passkeys.isSupported()) {
            return <p className="text-sm text-foreground">{t('This device cannot use passkeys. Please use a device that can.')}</p>;
        }

        return (
            <div className="space-y-2">
                <Button type="button" variant="outline" loading={proving} onClick={() => void proveWithPasskey()}>
                    <KeyRound className="size-4" aria-hidden />
                    {t('Confirm with a passkey')}
                </Button>
                {(passkeyFailure ?? errors.current_password) && (
                    <p className="text-sm text-destructive" role="alert">
                        {passkeyFailure ?? errors.current_password}
                    </p>
                )}
            </div>
        );
    }

    return (
        <>
            <Field label={t('Current password')} htmlFor={`${idPrefix}_password`} help={passwordHelp} error={errors.current_password}>
                <Input
                    id={`${idPrefix}_password`}
                    name={native ? 'current_password' : undefined}
                    type="password"
                    autoComplete="current-password"
                    autoFocus={autoFocus}
                    value={data.current_password}
                    onChange={(e) => onChange('current_password', e.target.value)}
                />
            </Field>
            {asksRecoveryCode && (
                <Field
                    label={t('Recovery code')}
                    htmlFor={`${idPrefix}_recovery_code`}
                    help={t('Enter one of the recovery codes you saved. Each code works once.')}
                    error={errors.recovery_code}
                >
                    <Input
                        id={`${idPrefix}_recovery_code`}
                        name={native ? 'recovery_code' : undefined}
                        type="text"
                        autoComplete="off"
                        value={data.recovery_code}
                        onChange={(e) => onChange('recovery_code', e.target.value)}
                    />
                </Field>
            )}
            {holdsTotp &&
                (useRecovery ? (
                    <Field
                        label={t('Recovery code')}
                        htmlFor={`${idPrefix}_recovery_code`}
                        help={t('Each recovery code can be used once, if you no longer have your authenticator.')}
                        error={errors.recovery_code}
                    >
                        <Input
                            id={`${idPrefix}_recovery_code`}
                            name={native ? 'recovery_code' : undefined}
                            type="text"
                            autoComplete="off"
                            value={data.recovery_code}
                            onChange={(e) => onChange('recovery_code', e.target.value)}
                        />
                    </Field>
                ) : (
                    <Field
                        label={t('Authenticator app code')}
                        htmlFor={`${idPrefix}_code`}
                        help={codeHelp ?? t('Enter the six-digit code shown in your authenticator app.')}
                        error={errors.code}
                    >
                        <OtpInput label={t('Authenticator app code')} value={data.code} onChange={(code) => onChange('code', code)} />
                        {native && <input type="hidden" name="code" value={data.code} />}
                    </Field>
                ))}
            {offersPasskey && (
                <div className="space-y-2">
                    <Button type="button" variant="outline" loading={proving} onClick={() => void proveWithPasskey()}>
                        <KeyRound className="size-4" aria-hidden />
                        {t('Confirm with a passkey instead')}
                    </Button>
                    {passkeyFailure && (
                        <p className="text-sm text-destructive" role="alert">
                            {passkeyFailure}
                        </p>
                    )}
                </div>
            )}
            {holdsTotp && allowRecoveryCode && (
                <p className="text-sm">
                    <button
                        type="button"
                        onClick={() => {
                            onResetSecondFactor();
                            setUseRecovery((v) => !v);
                        }}
                        className="text-link hover:underline"
                    >
                        {useRecovery ? t('Use an authenticator app code instead') : t('Use a recovery code instead')}
                    </button>
                </p>
            )}
        </>
    );
}
