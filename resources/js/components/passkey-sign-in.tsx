import { Passkeys } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { offerPasskeyLogin, PASSKEY_ROUTES, passkeyErrorKey } from '@/lib/passkeys';

/**
 * Arms the browser's passkey picker on the page's `autocomplete="email webauthn"` field and offers
 * the explicit button; renders nothing where WebAuthn is unsupported. `disabled` while the password is
 * on its way, which the button's own request would undo.
 */
export function PasskeySignIn({ disabled = false }: { disabled?: boolean }) {
    const t = useT();
    const [failure, setFailure] = useState<string | null>(null);
    // Arming the picker reports its own failure through the callback a refused ceremony uses.
    const acted = useRef(false);
    useEffect(() => {
        const mark = () => {
            acted.current = true;
        };
        document.addEventListener('pointerdown', mark, true);
        document.addEventListener('keydown', mark, true);

        return () => {
            document.removeEventListener('pointerdown', mark, true);
            document.removeEventListener('keydown', mark, true);
        };
    }, []);
    const [busy, setBusy] = useState(false);
    const onSuccess = (response: { redirect?: string }) => window.location.assign(response.redirect ?? '/');
    // Reached from the button and from the armed picker alike; an unsupported or dismissed picker is
    // swallowed before, so what arrives here is a refusal worth showing.
    const onError = (error: unknown) => {
        if (acted.current) {
            setFailure(t(passkeyErrorKey(error)));
        }
    };
    const passkey = usePasskeyVerify({ routes: PASSKEY_ROUTES.login, onSuccess, onError });

    const settle = useRef({ onSuccess, onError });
    useEffect(() => {
        settle.current = { onSuccess, onError };
    });
    useEffect(() => {
        // The browser shows its list only on a field whose autocomplete ends in `webauthn`.
        if (document.querySelector('input[autocomplete$="webauthn"]') === null) {
            return;
        }
        const left = new AbortController();
        offerPasskeyLogin(left.signal).then(
            (response) => response && !left.signal.aborted && settle.current.onSuccess(response),
            (error: unknown) => left.signal.aborted || settle.current.onError(error),
        );

        return () => {
            left.abort();
            Passkeys.cancel();
        };
    }, []);

    if (!passkey.isSupported) {
        return null;
    }

    return (
        <div className="space-y-1">
            <Button
                type="button"
                variant="outline"
                loading={busy}
                disabled={disabled}
                className="w-full"
                onClick={() => {
                    // Set here too: a click can arrive from a voice command with no pointer or key.
                    acted.current = true;
                    setFailure(null);
                    setBusy(true);
                    void passkey.verify().finally(() => setBusy(false));
                }}
            >
                <KeyRound className="size-4" aria-hidden />
                {t('Sign in with a passkey')}
            </Button>
            {failure && (
                <p className="text-sm text-destructive" role="alert">
                    {failure}
                </p>
            )}
        </div>
    );
}
