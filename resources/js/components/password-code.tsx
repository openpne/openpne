import { usePage } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { flushSync } from 'react-dom';
import { useT } from '@/lib/i18n';
import { wipeOnPageCache } from '@/lib/page-cache-wipe';

/** The code arrives as page flash, which Inertia keeps out of history, and is dropped as the page is stored or restored. */
export function useOncePasswordCode(): string | null {
    const flashed = usePage().flash.passwordCode;
    const [code, setCode] = useState<string | null>(() => (typeof flashed === 'string' ? flashed : null));
    useEffect(() => {
        if (typeof flashed === 'string') {
            setCode(flashed);
        }
    }, [flashed]);
    useEffect(() => wipeOnPageCache(window, () => flushSync(() => setCode(null))), []);

    return code;
}

export function PasswordCodeCard({ code, loginId }: { code: string; loginId?: string | null }) {
    const t = useT();

    return (
        <div className="space-y-3">
            <p className="flex items-start gap-1.5 text-sm text-foreground">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                {t('Write this down on paper now. It is shown only this once.')}
            </p>
            <dl className="space-y-3 rounded-md border-2 border-dashed border-foreground/30 p-4">
                {loginId && (
                    <div>
                        <dt className="text-sm text-muted-foreground">{t('Login ID')}</dt>
                        <dd className="font-mono text-lg wrap-anywhere">{loginId}</dd>
                    </div>
                )}
                <div>
                    <dt className="text-sm text-muted-foreground">{t('Password reset code')}</dt>
                    <dd data-password-code className="font-mono text-lg tracking-wide wrap-anywhere">{code}</dd>
                </div>
            </dl>
            <p className="text-sm text-muted-foreground">
                {t('If you forget your password, this code lets you set a new one. Keep it to yourself: whoever has it can sign in as you.')}
            </p>
        </div>
    );
}
