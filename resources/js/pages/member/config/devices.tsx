import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

interface Device {
    key: string;
    /** Null when the browser names nothing known. */
    name: string | null;
    ip: string | null;
    current: boolean;
    /** Null for a sign-in made before the time was kept. */
    signedInAt: string | null;
    lastActiveAt: string;
}

interface Props {
    /** The device in use first; null where the site's session driver cannot list them. */
    devices: Device[] | null;
}

const OTHERS = 'others';

export default function ConfigDevices({ devices }: Props) {
    const t = useT();
    const { externalOnly } = usePage<PageProps>().props;
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [ending, setEnding] = useState<string | null>(null);

    const logOut = async (target: string, title: string, description: string) => {
        if (await confirm({ title, description, confirmLabel: t('Log out'), danger: true })) {
            router.post(`/member/config/devices/${target}/delete`, {}, {
                preserveScroll: true,
                onStart: () => setEnding(target),
                onFinish: () => setEnding(null),
            });
        }
    };

    return (
        <SettingsSubpage title={t('Logged-in devices')}>
            <div className="space-y-6">
                <div className="space-y-2">
                    <p className="text-sm text-foreground">
                        {devices === null
                            ? t('This site cannot show which devices are logged in, but you can log out all of them except this one.')
                            : t('The browsers and apps logged in to your account.')}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {externalOnly ? t('If you see one you do not recognize, log it out and secure the account you sign in with.') : t('If you see one you do not recognize, log it out and change your password.')}
                    </p>
                </div>

                {devices !== null && (
                    <ul className="divide-y divide-border">
                        {devices.map((device) => {
                            const name = device.name ?? t('Unknown device');

                            return (
                                <li key={device.key} className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 py-4 first:pt-0 last:pb-0">
                                    <div className="space-y-0.5">
                                        <h2 className="text-base text-foreground">{name}</h2>
                                        <p className="text-sm text-muted-foreground">
                                            {device.current ? t('This device') : t('Last used :date', { date: absolute(device.lastActiveAt) })}
                                        </p>
                                        {device.signedInAt && (
                                            <p className="text-sm text-muted-foreground">{t('Logged in :date', { date: absolute(device.signedInAt) })}</p>
                                        )}
                                        {device.ip && <p className="text-sm break-all text-muted-foreground">{t('IP address :ip', { ip: device.ip })}</p>}
                                    </div>
                                    {!device.current && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            aria-label={t('Log out :device', { device: name })}
                                            loading={ending === device.key}
                                            disabled={ending !== null}
                                            onClick={() => void logOut(device.key, t('Log out :device?', { device: name }), t('It will have to log in again.'))}
                                        >
                                            {t('Log out')}
                                        </Button>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}

                {(devices === null || devices.some((device) => !device.current)) && (
                    <div className="border-t border-border pt-5">
                        <Button
                            type="button"
                            variant="outline"
                            loading={ending === OTHERS}
                            disabled={ending !== null}
                            onClick={() => void logOut(OTHERS, t('Log out all other devices?'), t('Only this device stays logged in.'))}
                        >
                            {t('Log out all other devices')}
                        </Button>
                    </div>
                )}
            </div>
        </SettingsSubpage>
    );
}
