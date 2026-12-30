import { router, usePage } from '@inertiajs/react';
import { Passkeys, ServerError } from '@laravel/passkeys';
import { ChevronRight, CircleAlert, KeyRound, Lock, Smartphone, Ticket } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type MutableRefObject, type ReactNode, type RefObject } from 'react';
import { flushSync } from 'react-dom';
import { Button, buttonVariants } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { OtpInput } from '@/components/ui/otp-input';
import { cn } from '@/lib/utils';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';
import { PASSKEY_ROUTES, passkeyErrorKey, withConsentToken } from '@/lib/passkeys';
import { confirmedWith, noMethodReason, usableMethods, type ReauthMethod, type ReauthPurpose, type ReauthState } from '@/lib/reauth-methods';
import type { PageProps } from '@/types';

/** A grant the server issued; `expiresAt` is this browser's clock, so a form can ask again before it sends. */
export interface ReauthGrant {
    id: string;
    expiresAt: number;
}

/** The operation a check with no grant runs: confirming sends it, with the proof, as an Inertia visit. */
export interface ReauthAction {
    url: string;
    method: 'post' | 'delete';
    /** Sent as a native form instead, for an answer that is not an Inertia page. */
    native?: { csrfToken: string; fields?: Record<string, string> };
}

interface PanelProps {
    purpose: ReauthPurpose;
    /** What the purpose acts on, such as the AI account a token is for. */
    subject?: string;
    /** The consent screen's `auth_token`, which the server matches with the subject. */
    consentToken?: string;
    state: ReauthState;
    /** For a purpose that takes grants; `reply` carries what the check made beside the grant. */
    onConfirmed?: (grant: ReauthGrant, reply: Record<string, unknown>) => void;
    /** The page drew a state that has since changed, so nothing was checked. */
    onStale?: () => void;
    /** For a purpose with no grant, which `onConfirmed` is then not called for. */
    action?: ReauthAction;
    codeHelp?: string;
    /** Called as the member leaves to sign in at another service, for a page whose choices would be lost. */
    onLeave?: () => void;
    /**
     * Moved on by the host as it opens, closes or unmounts the panel, and by the panel's own `invalidate`; an answer begun before is dropped.
     * A 401 from the check or the passkey ceremony still goes to sign-in, the server having ended the login; an operation's own answer (`run`) drops it like the rest.
     */
    opening: MutableRefObject<number>;
    onGone?: () => void;
    /** Offered where nothing is left to do here; without it the panel shows no close button. */
    onClose?: () => void;
    initialMethod?: ReauthMethod;
    /** The previous page load's errors, for a native form. */
    initialErrors?: Partial<Record<FieldName, string>>;
}

interface Props extends Omit<PanelProps, 'opening' | 'onGone' | 'onClose' | 'initialMethod' | 'initialErrors'> {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** What the check is for, under the title. */
    lead: string;
    /** Why it opened again, such as a grant that ran out. */
    notice?: string | null;
    /** Where closing goes once the target was found gone, for a page that went with it; the page reloads otherwise. */
    goneHref?: string;
    /** Where focus goes on closing when the button that opened the dialog is gone, as a confirmed check replaces it with the form. */
    focusAfter?: RefObject<HTMLElement | null>;
}

/** Which check the member left for another service, on the page they come back to. */
export interface ReauthReturned {
    purpose: ReauthPurpose;
    subject: string | null;
    lead: string;
    /** The operation the check runs, where it does. */
    url: string | null;
}

type FieldName = 'current_password' | 'code' | 'recovery_code';
type View = ReauthMethod | 'chooser' | 'none' | 'gone';

const EMPTY: Record<FieldName, string> = { current_password: '', code: '', recovery_code: '' };

/** The server's own 401 for a login that has to sign in again, which it has already ended. */
const RELOGIN_URL = '/login';

/** One method at a time, the strongest this device can use first (docs/internals/security.md, "Grants"). */
export function ReauthPanel({ purpose, subject, consentToken, state, onConfirmed, onStale, action, codeHelp, onLeave, opening, onGone, onClose, initialMethod, initialErrors }: PanelProps) {
    const t = useT();
    const { user } = usePage<PageProps>().props.auth;
    const { passwordHelpNotice: hold, passwordRecovery } = usePage<PageProps>().props;
    const held = (hold?.refuses?.includes(purpose) && hold.heldUntil) || null;
    const { absolute } = useDateFormat();
    const supported = useMemo(() => Passkeys.isSupported(), []);
    const usable = usableMethods(state, supported, purpose);
    // New recovery codes take an authenticator code whichever way the member proves themselves.
    const codeBesidePasskey = purpose === 'mfa-recovery-codes' && state.totp;
    const external = state.external ?? null;
    const confirmed = confirmedWith(state, purpose, subject);
    const strongest = (confirmed === null ? undefined : usable.find((method) => method !== 'passkey')) ?? usable[0] ?? 'none';
    const firstView: View = initialMethod !== undefined && usable.includes(initialMethod) ? initialMethod : strongest;
    const [view, setView] = useState<View>(firstView);
    const [fields, setFields] = useState(EMPTY);
    const [errors, setErrors] = useState<Partial<Record<FieldName | 'form', string>>>(() =>
        // A spent or lapsed passkey proof comes back on the password field, which the passkey view does not show.
        firstView === 'passkey' ? { form: initialErrors?.current_password, code: initialErrors?.code } : { ...initialErrors },
    );
    const [busy, setBusy] = useState(false);
    // The panel's own form, so a native operation sends what is typed without copying it anywhere else.
    const nativeForm = useRef<HTMLFormElement>(null);

    const invalidate = useCallback(() => {
        opening.current += 1;
        setBusy(false);
    }, [opening]);

    useEffect(() => invalidate, [invalidate, purpose, subject]);

    // A page kept in the back/forward cache also holds what was typed.
    useEffect(
        () =>
            wipeOnPageCache(window, () => {
                flushSync(() => {
                    invalidate();
                    setFields(EMPTY);
                });
            }),
        [invalidate],
    );

    const showGone = () => {
        setView('gone');
        onGone?.();
    };

    const granted = (body: { grant: string; expiresIn: number } & Record<string, unknown>) => {
        onConfirmed?.({ id: body.grant, expiresAt: Date.now() + body.expiresIn * 1000 }, body);
    };

    const run = (target: ReauthAction, data: Partial<Record<FieldName, string>>) => {
        const mine = opening.current;
        if (target.native) {
            nativeForm.current?.submit();

            return;
        }
        router.visit(target.url, {
            method: target.method,
            data,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (mine === opening.current) {
                    onClose?.();
                }
            },
            onError: (invalid) => {
                if (mine !== opening.current) {
                    return;
                }
                // A spent or lapsed passkey proof comes back on the password field, which the passkey view does not show.
                setErrors(
                    view === 'passkey'
                        ? { form: invalid.current_password, code: invalid.code }
                        : { current_password: invalid.current_password, code: invalid.code, recovery_code: invalid.recovery_code },
                );
            },
            onHttpException: (response) => {
                if (mine !== opening.current) {
                    return false;
                }
                if (response.status === 401) {
                    window.location.assign(RELOGIN_URL);

                    return false;
                }
                if (response.status === 404 && subject !== undefined) {
                    showGone();

                    return false;
                }
                setErrors({ form: t(response.status === 429 ? 'Too many attempts. Please wait a moment and try again.' : 'Something went wrong. Please try again.') });

                return false;
            },
            onNetworkError: () => {
                if (mine === opening.current) {
                    setErrors({ form: t('Something went wrong. Please try again.') });
                }

                return false;
            },
            onFinish: () => {
                if (mine === opening.current) {
                    setBusy(false);
                }
            },
        });
    };

    const switchTo = (next: View) => {
        invalidate();
        setView(next);
        setFields((current) => ({ ...EMPTY, current_password: current.current_password }));
        setErrors({});
    };

    const submitPassword = async (event: FormEvent) => {
        event.preventDefault();
        const mine = opening.current;
        setBusy(true);
        setErrors({});
        const body: Partial<Record<FieldName | 'subject' | 'auth_token', string>> = { ...(external === null && { current_password: fields.current_password }) };
        if (subject !== undefined) {
            body.subject = subject;
        }
        if (consentToken !== undefined) {
            body.auth_token = consentToken;
        }
        if (view === 'totp') {
            body.code = fields.code;
        }
        if (view === 'recovery') {
            body.recovery_code = fields.recovery_code;
        }
        if (action) {
            delete body.subject;
            run(action, body);

            return;
        }
        try {
            const response = await fetch(`/member/reauth/${purpose}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify(body),
            });
            if (response.status === 401) {
                window.location.assign(RELOGIN_URL);

                return;
            }
            const reply: unknown = response.status === 201 || response.status === 422 ? await response.json() : null;
            if (mine !== opening.current) {
                return;
            }
            if (response.status === 409) {
                onStale?.();

                return;
            }
            if (response.status === 201) {
                granted(reply as { grant: string; expiresIn: number });
            } else if (response.status === 422) {
                const { errors: invalid } = reply as { errors?: Record<string, string[]> };
                const first = (key: string) => invalid?.[key]?.[0];
                setErrors({ current_password: first('current_password'), code: first('code'), recovery_code: first('recovery_code') });
            } else {
                setErrors({ form: t(response.status === 429 ? 'Too many attempts. Please wait a moment and try again.' : 'Something went wrong. Please try again.') });
            }
        } catch {
            if (mine !== opening.current) {
                return;
            }
            setErrors({ form: t('Something went wrong. Please try again.') });
        }
        setBusy(false);
    };

    const proveWithPasskey = async () => {
        const mine = opening.current;
        setBusy(true);
        setErrors({});
        const query = new URLSearchParams(subject === undefined ? { purpose } : { purpose, subject });
        try {
            const reply = await withConsentToken(consentToken, () =>
                Passkeys.verify({
                    routes: { options: `${PASSKEY_ROUTES.reauth.options}?${query.toString()}`, submit: PASSKEY_ROUTES.reauth.submit },
                }),
            );
            if (mine !== opening.current) {
                return;
            }
            if (action) {
                run(action, codeBesidePasskey ? { code: fields.code } : {});

                return;
            }
            granted(reply as unknown as { grant: string; expiresIn: number });
        } catch (error) {
            if (error instanceof ServerError && error.status === 401) {
                window.location.assign(RELOGIN_URL);

                return;
            }
            if (mine !== opening.current) {
                return;
            }
            if (error instanceof ServerError && error.status === 409) {
                onStale?.();

                return;
            }
            if (action && subject !== undefined && error instanceof ServerError && error.status === 404) {
                showGone();
                setBusy(false);

                return;
            }
            setErrors({ form: t(passkeyErrorKey(error)) });
        }
        setBusy(false);
    };

    const others = usable.filter((method) => method !== view);
    const switcher =
        held === null && others.length > 0 && view !== 'chooser' && view !== 'none' && view !== 'gone' ? (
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

    const accounts = external?.providers.map((provider) => provider.name).join(', ') ?? '';
    const password = external ? (
        <p className="text-sm text-foreground" role={errors.current_password ? 'alert' : 'status'}>
            {errors.current_password ?? t('You signed in with :name just now.', { name: confirmed ?? '' })}
        </p>
    ) : (
        <Field label={t('Password')} htmlFor="reauth_password" error={errors.current_password}>
            <Input
                id="reauth_password"
                type="password"
                name={action?.native ? 'current_password' : undefined}
                autoComplete="current-password"
                value={fields.current_password}
                onChange={(e) => setFields({ ...fields, current_password: e.target.value })}
            />
        </Field>
    );

    const code = (
        <Field label={t('Authenticator app code')} htmlFor="reauth_code" help={codeHelp ?? t('The six-digit code shown in your authenticator app')} error={errors.code}>
            <OtpInput id="reauth_code" label={t('Authenticator app code')} value={fields.code} onChange={(next) => setFields({ ...fields, code: next })} />
        </Field>
    );

    const nativeFields = action?.native ? (
        <>
            <input type="hidden" name="_token" value={action.native.csrfToken} />
            {/* The method comes back with a refused proof, so the page shows the same one again. */}
            <input type="hidden" name="method" value={view} />
            {Object.entries(action.native.fields ?? {}).map(([name, value]) => (
                <input key={name} type="hidden" name={name} value={value} />
            ))}
            {(view === 'totp' || codeBesidePasskey) && <input type="hidden" name="code" value={fields.code} />}
        </>
    ) : null;

    let body: ReactNode;
    if (held) {
        body = (
            <div className="space-y-4">
                <p className="text-sm text-foreground">{t('Your password was set with the help of another member, so this cannot be done until :time.', { time: absolute(held) })}</p>
                {onClose && (
                    <Button variant="outline" className="w-full" onClick={onClose}>
                        {t('Close')}
                    </Button>
                )}
            </div>
        );
    } else if (view === 'gone') {
        body = (
            <div className="space-y-4">
                <p className="text-sm text-foreground" role="status">
                    {t('This has already been deleted.')}
                </p>
                {onClose && (
                    <Button variant="outline" className="w-full" onClick={onClose}>
                        {t('Close')}
                    </Button>
                )}
            </div>
        );
    } else if (view === 'passkey') {
        const content = (
            <>
                {codeBesidePasskey && (
                    <>
                        <p className="text-sm text-foreground">{t('New recovery codes also need a code from your authenticator app.')}</p>
                        {code}
                    </>
                )}
                <Button className="w-full" loading={busy} onClick={() => void proveWithPasskey()}>
                    <KeyRound className="size-4" aria-hidden />
                    {t('Confirm with a passkey')}
                </Button>
                <p className="text-sm text-muted-foreground">{t('Confirm with the screen lock on this device (fingerprint, face or PIN).')}</p>
                {formError}
                {switcher}
            </>
        );
        // Sent only by run() once the passkey is confirmed, never by Enter in a field.
        body = action?.native ? (
            <form ref={nativeForm} className="space-y-3" method="post" action={action.url} onSubmit={(e) => e.preventDefault()}>
                {nativeFields}
                {content}
            </form>
        ) : (
            <div className="space-y-3">{content}</div>
        );
    } else if (view === 'chooser') {
        const rows: Record<ReauthMethod, [ReactNode, string, string | null]> = {
            passkey: [<KeyRound key="i" className="size-5" aria-hidden />, t('Passkey'), t('Confirm with your screen lock')],
            totp: [<Smartphone key="i" className="size-5" aria-hidden />, external ? t(':name and authenticator app code', { name: accounts }) : t('Password and authenticator app code'), null],
            recovery: [<Ticket key="i" className="size-5" aria-hidden />, external ? t(':name and recovery code', { name: accounts }) : t('Password and recovery code'), state.totp ? t('If you cannot use your authenticator app') : null],
            password: [<Lock key="i" className="size-5" aria-hidden />, external ? accounts : t('Password'), null],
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
        const reason = noMethodReason(state, supported, purpose);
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
                        {reason === 'codes-paused' && (
                            <p className="text-sm text-muted-foreground">
                                {t('New recovery codes need an authenticator app code, which is paused after too many wrong ones. Try again tomorrow.')}
                            </p>
                        )}
                        {reason === 'passkey-needed' && <p className="text-sm text-muted-foreground">{t('This device cannot use passkeys. Please use a device that can.')}</p>}
                        <p className="text-sm text-muted-foreground">{t('If none of these work, ask the site administrator.')}</p>
                    </div>
                </div>
                {onClose && (
                    <Button variant="outline" className="w-full" onClick={onClose}>
                        {t('Close')}
                    </Button>
                )}
            </div>
        );
    } else if (external && (confirmed === null || errors.current_password)) {
        const query = new URLSearchParams(subject === undefined ? { purpose } : { purpose, subject });
        body = (
            <div className="space-y-3">
                {errors.current_password && (
                    <p className="text-sm text-destructive" role="alert">
                        {errors.current_password}
                    </p>
                )}
                {external.providers.map((provider) => (
                    // Not a visit of Inertia's: it leads out of the site.
                    <a key={provider.key} href={`/member/reauth/with/${provider.key}?${query.toString()}`} onClick={onLeave} className={cn(buttonVariants(), 'w-full')}>
                        {t('Confirm with :name', { name: provider.name })}
                    </a>
                ))}
                <p className="text-sm text-muted-foreground">
                    {view === 'password' ? t('You sign in there again, then come back here.') : t('You sign in there again, then come back here to enter the code.')}
                </p>
                {switcher}
            </div>
        );
    } else {
        body = (
            <form
                ref={nativeForm}
                className="space-y-4"
                {...(action?.native ? { method: 'post', action: action.url } : {})}
                onSubmit={(e) => {
                    if (action?.native) {
                        setBusy(true);

                        return;
                    }
                    void submitPassword(e);
                }}
            >
                {nativeFields}
                {view === 'recovery' && state.passkey && !supported && (
                    <p className="text-sm text-foreground">{external ? t('This device cannot use passkeys, so confirm with a recovery code.') : t('This device cannot use passkeys, so confirm with your password and a recovery code.')}</p>
                )}
                {/* Not sent: it tells a password manager which account the password belongs to. */}
                {!external && <input type="text" id="reauth_username" autoComplete="username" value={user?.email ?? user?.loginId ?? ''} readOnly hidden />}
                {password}
                {passwordRecovery && !external && (
                    <p className="text-sm">
                        <a href={passwordRecovery} className="text-link hover:underline">
                            {t('Forgot your password?')}
                        </a>
                    </p>
                )}
                {view === 'totp' && code}
                {view === 'recovery' && (
                    <Field label={t('Recovery code')} htmlFor="reauth_recovery_code" help={t('One of the codes you saved. Each code works once.')} error={errors.recovery_code}>
                        <Input
                            id="reauth_recovery_code"
                            type="text"
                            name={action?.native ? 'recovery_code' : undefined}
                            autoComplete="off"
                            value={fields.recovery_code}
                            onChange={(e) => setFields({ ...fields, recovery_code: e.target.value })}
                        />
                    </Field>
                )}
                {formError}
                <Button type="submit" className="w-full" loading={busy}>
                    {external && view === 'password' ? t('Continue') : t('Confirm')}
                </Button>
                {switcher}
            </form>
        );
    }

    return (
        <div className="space-y-4">
            {body}
        </div>
    );
}

export function ReauthDialog({ open, onOpenChange, lead, notice, goneHref, focusAfter, onStale, ...panel }: Props) {
    const t = useT();
    // Moved on by every close, opening and unmount here (and by the panel's own invalidate), so a check still on its way sends no operation.
    const opening = useRef(0);
    const gone = useRef(false);
    const [round, setRound] = useState(0);

    useEffect(() => {
        opening.current += 1;
        if (open) {
            gone.current = false;
            setRound((current) => current + 1);
        }
    }, [open]);

    useEffect(
        () => () => {
            opening.current += 1;
        },
        [],
    );

    // Back from signing in elsewhere for this check: it goes on where the member left.
    const returned = usePage().flash?.reauthReturned as ReauthReturned | undefined;
    const { purpose, subject } = panel;
    useEffect(() => {
        if (returned?.purpose === purpose && returned.subject === (subject ?? null)) {
            onOpenChange(true);
        }
        // Once, as the page arrives.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // However it closes, a dialog that found its target gone leaves the page showing what is left.
    const changeOpen = (next: boolean) => {
        if (!next) {
            opening.current += 1;
        }
        if (!next && gone.current) {
            if (goneHref === undefined) {
                router.reload();
            } else {
                router.visit(goneHref);
            }
        }
        onOpenChange(next);
    };

    return (
        <Dialog open={open} onOpenChange={changeOpen}>
            <DialogContent closeLabel={t('Close')} focusAfter={focusAfter}>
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
                    <ReauthPanel
                        key={round}
                        {...panel}
                        opening={opening}
                        onGone={() => {
                            gone.current = true;
                        }}
                        onClose={() => changeOpen(false)}
                        onStale={
                            onStale ??
                            (() => {
                                changeOpen(false);
                                router.reload();
                            })
                        }
                    />
                </div>
            </DialogContent>
        </Dialog>
    );
}
