import { Passkeys, ServerError } from '@laravel/passkeys';
import { ChevronRight, CircleAlert, KeyRound, Lock, Smartphone, Ticket } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import type { ReauthPurpose } from '@/components/reauth-fields';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { OtpInput } from '@/components/ui/otp-input';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { PASSKEY_ROUTES, passkeyErrorKey } from '@/lib/passkeys';
import { noMethodReason, usableMethods, type ReauthMethod, type ReauthState } from '@/lib/reauth-methods';

/** A grant the server issued; `expiresAt` is this browser's clock, so a form can ask again before it sends. */
export interface ReauthGrant {
    id: string;
    expiresAt: number;
}

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    purpose: ReauthPurpose;
    /** What the check is for, under the title. */
    lead: string;
    state: ReauthState;
    /** Why it opened again, such as a grant that ran out. */
    notice?: string | null;
    onConfirmed: (grant: ReauthGrant) => void;
}

type FieldName = 'current_password' | 'code' | 'recovery_code';
type View = ReauthMethod | 'chooser' | 'none';

const EMPTY: Record<FieldName, string> = { current_password: '', code: '', recovery_code: '' };

/** The server's own 401 for a login that has to sign in again, which it has already ended. */
const RELOGIN_URL = '/login';

/** One method at a time, the strongest this device can use first (docs/internals/security.md, "Grants"). */
export function ReauthDialog({ open, onOpenChange, purpose, lead, state, notice, onConfirmed }: Props) {
    const t = useT();
    const supported = useMemo(() => Passkeys.isSupported(), []);
    const usable = usableMethods(state, supported);
    const [view, setView] = useState<View>(usable[0] ?? 'none');
    const [fields, setFields] = useState(EMPTY);
    const [errors, setErrors] = useState<Partial<Record<FieldName | 'form', string>>>({});
    // Opened by a press rather than a Radix trigger, which is the only place Radix returns focus to on close.
    const opener = useRef<HTMLElement | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (open) {
            setView(usable[0] ?? 'none');
            setFields(EMPTY);
            setErrors({});
        }
        // Reset only on opening: `usable` is rebuilt every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const confirmed = (body: { grant: string; expiresIn: number }) => {
        onConfirmed({ id: body.grant, expiresAt: Date.now() + body.expiresIn * 1000 });
    };

    const switchTo = (next: View) => {
        setView(next);
        setFields((current) => ({ ...EMPTY, current_password: current.current_password }));
        setErrors({});
    };

    const submitPassword = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setErrors({});
        const body: Partial<Record<FieldName, string>> = { current_password: fields.current_password };
        if (view === 'totp') {
            body.code = fields.code;
        }
        if (view === 'recovery') {
            body.recovery_code = fields.recovery_code;
        }
        try {
            const response = await fetch(`/member/reauth/${purpose}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify(body),
            });
            if (response.status === 201) {
                confirmed(await response.json());
            } else if (response.status === 401) {
                window.location.assign(RELOGIN_URL);

                return;
            } else if (response.status === 422) {
                const reply = (await response.json()) as { errors?: Record<string, string[]> };
                const first = (key: string) => reply.errors?.[key]?.[0];
                setErrors({ current_password: first('current_password'), code: first('code'), recovery_code: first('recovery_code') });
            } else {
                setErrors({ form: t(response.status === 429 ? 'Too many attempts. Please wait a moment and try again.' : 'Something went wrong. Please try again.') });
            }
        } catch {
            setErrors({ form: t('Something went wrong. Please try again.') });
        }
        setBusy(false);
    };

    const proveWithPasskey = async () => {
        setBusy(true);
        setErrors({});
        try {
            const reply = await Passkeys.verify({
                routes: { options: `${PASSKEY_ROUTES.reauth.options}?purpose=${purpose}`, submit: PASSKEY_ROUTES.reauth.submit },
            });
            confirmed(reply as unknown as { grant: string; expiresIn: number });
        } catch (error) {
            if (error instanceof ServerError && error.status === 401) {
                window.location.assign(RELOGIN_URL);

                return;
            }
            setErrors({ form: t(passkeyErrorKey(error)) });
        }
        setBusy(false);
    };

    const others = usable.filter((method) => method !== view);
    const switcher =
        others.length > 0 && view !== 'chooser' && view !== 'none' ? (
            <p className="text-sm">
                <button type="button" className="text-link hover:underline" onClick={() => switchTo(others.length === 1 ? (others[0] ?? 'chooser') : 'chooser')}>
                    {t('Confirm another way')}
                </button>
            </p>
        ) : null;
    const formError = errors.form ? (
        <p className="text-sm text-destructive" role="alert">
            {errors.form}
        </p>
    ) : null;

    const password = (
        <Field label={t('Password')} htmlFor="reauth_password" error={errors.current_password}>
            <Input
                id="reauth_password"
                type="password"
                autoComplete="current-password"
                value={fields.current_password}
                onChange={(e) => setFields({ ...fields, current_password: e.target.value })}
            />
        </Field>
    );

    let body: ReactNode;
    if (view === 'passkey') {
        body = (
            <div className="space-y-3">
                <Button className="w-full" loading={busy} onClick={() => void proveWithPasskey()}>
                    <KeyRound className="size-4" aria-hidden />
                    {t('Confirm with a passkey')}
                </Button>
                <p className="text-sm text-muted-foreground">{t('Confirm with the screen lock on this device (fingerprint, face or PIN).')}</p>
                {formError}
                {switcher}
            </div>
        );
    } else if (view === 'chooser') {
        const rows: Record<ReauthMethod, [ReactNode, string, string | null]> = {
            passkey: [<KeyRound key="i" className="size-5" aria-hidden />, t('Passkey'), t('Confirm with your screen lock')],
            totp: [<Smartphone key="i" className="size-5" aria-hidden />, t('Password and authenticator app code'), null],
            recovery: [<Ticket key="i" className="size-5" aria-hidden />, t('Password and recovery code'), state.totp ? t('If you cannot use your authenticator app') : null],
            password: [<Lock key="i" className="size-5" aria-hidden />, t('Password'), null],
        };
        body = (
            <div className="space-y-3">
                <p className="text-sm text-foreground">{t('Choose how to confirm it is you.')}</p>
                <div className="space-y-2">
                    {usable.map((method) => (
                        <button
                            key={method}
                            type="button"
                            className="flex w-full items-center gap-3 rounded-field border border-border px-4 py-3 text-left transition hover:bg-accent"
                            onClick={() => switchTo(method)}
                        >
                            {rows[method][0]}
                            <span className="flex-1">
                                <span className="block text-sm text-foreground">{rows[method][1]}</span>
                                {rows[method][2] && <span className="block text-sm text-muted-foreground">{rows[method][2]}</span>}
                            </span>
                            <ChevronRight className="size-4" aria-hidden />
                        </button>
                    ))}
                </div>
            </div>
        );
    } else if (view === 'none') {
        const reason = noMethodReason(state, supported);
        body = (
            <div className="space-y-4">
                <div className="flex gap-2">
                    <CircleAlert className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                    <div className="space-y-2">
                        <p className="text-sm text-foreground">{t('There is no way to confirm it is you right now.')}</p>
                        {reason === 'passkey-unsupported' && (
                            <p className="text-sm text-muted-foreground">
                                {t('This device cannot use passkeys, and no recovery codes are left. Open this on a device that can use passkeys.')}
                            </p>
                        )}
                        {reason === 'totp-paused' && (
                            <p className="text-sm text-muted-foreground">{t('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.')}</p>
                        )}
                        <p className="text-sm text-muted-foreground">{t('If none of these work, ask the site administrator.')}</p>
                    </div>
                </div>
                <Button variant="outline" className="w-full" onClick={() => onOpenChange(false)}>
                    {t('Close')}
                </Button>
            </div>
        );
    } else {
        body = (
            <form className="space-y-4" onSubmit={(e) => void submitPassword(e)}>
                {view === 'recovery' && state.passkey && !supported && (
                    <p className="text-sm text-foreground">{t('This device cannot use passkeys, so confirm with your password and a recovery code.')}</p>
                )}
                {password}
                {view === 'totp' && (
                    <Field label={t('Authenticator app code')} htmlFor="reauth_code" help={t('The six-digit code shown in your authenticator app')} error={errors.code}>
                        <OtpInput id="reauth_code" label={t('Authenticator app code')} value={fields.code} onChange={(code) => setFields({ ...fields, code })} />
                    </Field>
                )}
                {view === 'recovery' && (
                    <Field label={t('Recovery code')} htmlFor="reauth_recovery_code" help={t('One of the codes you saved. Each code works once.')} error={errors.recovery_code}>
                        <Input
                            id="reauth_recovery_code"
                            type="text"
                            autoComplete="off"
                            value={fields.recovery_code}
                            onChange={(e) => setFields({ ...fields, recovery_code: e.target.value })}
                        />
                    </Field>
                )}
                {formError}
                <Button type="submit" className="w-full" loading={busy}>
                    {t('Confirm')}
                </Button>
                {switcher}
            </form>
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                closeLabel={t('Close')}
                onOpenAutoFocus={() => {
                    opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
                }}
                onCloseAutoFocus={(event) => {
                    if (opener.current?.isConnected) {
                        event.preventDefault();
                        opener.current.focus({ preventScroll: true });
                    }
                }}
            >
                <div className="space-y-4">
                    <div className="space-y-1 pr-8">
                        <DialogTitle asChild>
                            <Heading as="h2" variant="section">
                                {t('Identity check')}
                            </Heading>
                        </DialogTitle>
                        <DialogDescription asChild>
                            <p className="text-sm text-muted-foreground">{lead}</p>
                        </DialogDescription>
                    </div>
                    {notice && (
                        <p className="text-sm text-foreground" role="status">
                            {notice}
                        </p>
                    )}
                    {body}
                </div>
            </DialogContent>
        </Dialog>
    );
}
