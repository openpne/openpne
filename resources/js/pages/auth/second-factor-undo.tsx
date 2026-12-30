import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

type Registration = { id: number; label: string; at: string; device: string };
type Props = PageProps & { token: string; registrations: Registration[]; includesLater: boolean; earlier: Registration[] };

function Rows({ rows }: { rows: Registration[] }) {
    const t = useT();

    return (
        <ul className="divide-y divide-border border-y border-border">
            {rows.map((registration) => (
                <li key={registration.id} className="space-y-0.5 py-3">
                    <p className="text-base text-foreground">{registration.label}</p>
                    <p className="text-sm text-muted-foreground">{t('Registered: :date', { date: registration.at })}</p>
                    <p className="text-sm text-muted-foreground">{t('Registered from: :device', { device: registration.device })}</p>
                </li>
            ))}
        </ul>
    );
}

// Token landing reachable logged-in or out; the POST below takes the registrations back, not this
// GET render, so a prefetch cannot.
export default function SecondFactorUndo() {
    const t = useT();
    const { token, registrations, includesLater, earlier, externalOnly } = usePage<Props>().props;
    const { post, processing } = useForm({});

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        post(`/member/config/second-factor/undo/${token}`);
    }

    const title = t('Cancel a registration you do not recognize');

    return (
        <AuthLayout title={title}>
            <Head title={title} />

            <p className="text-sm text-foreground">{t('These will be removed from your account:')}</p>

            <Rows rows={registrations} />

            <div className="space-y-2 text-sm text-muted-foreground">
                {includesLater && (
                    <p>{t('Whatever was registered later is removed too. If you added one of them yourself, register it again afterwards.')}</p>
                )}
                <p>{externalOnly
                        ? t('Every device will be logged out, and your recovery codes will stop working.')
                        : t('Every device will be logged out, and your recovery codes and current password will stop working. You then set a new password by email.')}</p>
            </div>

            {earlier.length > 0 && (
                <div className="space-y-3">
                    <p className="text-sm text-foreground">
                        {t('These were registered earlier and will stay. If you do not recognize them either, use the link in the mail about the oldest one you do not recognize instead of this page.')}
                    </p>
                    <Rows rows={earlier} />
                </div>
            )}

            <form onSubmit={submit} className="space-y-4">
                <Button type="submit" variant="destructive" loading={processing} className="w-full">
                    {t('Cancel the registration')}
                </Button>
            </form>
        </AuthLayout>
    );
}
