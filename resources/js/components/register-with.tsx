import { usePage } from '@inertiajs/react';
import { buttonVariants } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** What the server's `ExternalRegistration::shown()` reports: the account the form is filled in with, or the providers to choose one of. */
export interface RegisterExternal {
    account: { name: string; label: string | null; declineUrl: string } | null;
    providers: { name: string; url: string }[];
    /** What the provider calls the person, where it makes them a member. */
    nickname?: string;
}

export function RegisterProviders({ providers, or }: { providers: RegisterExternal['providers']; or: string | null }) {
    const t = useT();
    if (providers.length === 0) {
        return null;
    }

    return (
        <div className="space-y-3">
            {providers.map((provider) => (
                // Leaves the site, so not an Inertia visit.
                <a key={provider.url} href={provider.url} className={cn(buttonVariants({ variant: 'outline' }), 'w-full')}>
                    {t('Register with :name', { name: provider.name })}
                </a>
            ))}
            {or !== null && <p className="text-center text-sm text-muted-foreground">{or}</p>}
        </div>
    );
}

export function RegisterAccount({ account }: { account: NonNullable<RegisterExternal['account']> }) {
    const t = useT();
    const { externalOnly } = usePage<PageProps>().props;

    return (
        <div className="space-y-1">
            <p className="text-sm text-foreground wrap-anywhere">
                {account.label === null
                    ? t('You will sign in with your :name account.', { name: account.name })
                    : t('You will sign in with your :name account (:account).', { name: account.name, account: account.label })}
            </p>
            <p className="text-sm">
                <a href={account.declineUrl} className="text-link hover:underline">
                    {externalOnly ? t('Use another account') : t('Use a password instead')}
                </a>
            </p>
        </div>
    );
}
