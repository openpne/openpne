import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { FormSection } from '@/components/ui/field';
import { InstantRadioGroup } from '@/components/ui/instant-radio-group';
import { useT } from '@/lib/i18n';
import { keepingMember, turnOff, turnOn } from '@/lib/offline/device';
import { useOutbox } from '@/lib/offline/outbox';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

/** Kept in this browser and not on the account: another device of the same member makes its own choice. */
export function OfflineSetting({ memberId }: { memberId: number }) {
    const t = useT();
    const confirm = useConfirm();
    const date = useDateFormat();
    const unsent = useOutbox().length;
    const writesTalk = usePage<PageProps>().props.enabledFeatures.groupTalk;
    const [on, setOn] = useState(keepingMember() === memberId);
    const [working, setWorking] = useState(false);
    const [failed, setFailed] = useState(false);
    const [kept, setKept] = useState<number | null>(null);

    const choose = async (value: string) => {
        const wanted = value === 'on';
        if (!wanted && unsent > 0 && !(await confirm({ title: t('Turn off and delete the unsent messages (:count)?', { count: unsent }), confirmLabel: t('Turn off'), danger: true }))) {
            return;
        }
        setOn(wanted);
        setKept(null);
        setFailed(false);
        setWorking(true);
        try {
            if (wanted) {
                const refreshed = await turnOn(memberId);
                setKept('at' in refreshed ? refreshed.at : null);
            } else {
                await turnOff();
            }
        } catch {
            setOn(false);
            setFailed(true);
        } finally {
            setWorking(false);
        }
    };

    return (
        <FormSection
            title={t('Use without a connection')}
            headingLevel="h3"
            description={[
                t('Keeps the latest posts, notifications and messages on this device, to read without a connection.'),
                ...(writesTalk ? [t('In talk you can also write: it is sent once there is a connection.')] : []),
                t('Anyone who can open this device can read them, so leave this off on a shared one. Logging out deletes them.'),
            ].join(document.documentElement.lang === 'ja' ? '' : ' ')}
        >
            <InstantRadioGroup
                legend={t('Use without a connection')}
                name="offline"
                options={[
                    { value: 'on', label: t('Use on this device') },
                    { value: 'off', label: t('Do not use') },
                ]}
                value={on ? 'on' : 'off'}
                onChoose={(value) => void choose(value)}
                disabled={working}
                error={failed ? t('Something went wrong. Please try again.') : undefined}
            />
            <p aria-live="polite" className="min-h-5 text-sm text-muted-foreground">
                {working && on && t('Bringing them to this device…')}
                {kept !== null && `✓ ${t('On this device, as of :at.', { at: date.clockTime(new Date(kept).toISOString()) })}`}
            </p>
        </FormSection>
    );
}
