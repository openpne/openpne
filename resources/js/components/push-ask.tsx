import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { isDismissed } from '@/components/push-prompt';
import { useT } from '@/lib/i18n';
import type { Chrome } from '@/lib/member-chrome';
import { permissionState, subscribeThisDevice } from '@/lib/push';
import { isStandalone } from '@/lib/standalone';
import type { PageProps } from '@/types';

const ANSWERED_KEY = 'openpne-push-asked';

function isAnswered(): boolean {
    try {
        return window.localStorage.getItem(ANSWERED_KEY) === '1';
    } catch {
        // With nowhere to keep the answer it would be asked on every page.
        return true;
    }
}

function keepAnswer(): void {
    try {
        window.localStorage.setItem(ANSWERED_KEY, '1');
    } catch {
        // Asked again on a later page.
    }
}

/** Asks once in the installed app whether to turn push on (docs/internals/notifications.md, "Web push"). */
export function PushAsk({ chrome }: { chrome: Chrome }) {
    const t = useT();
    const confirm = useConfirm();
    const { url, props } = usePage<PageProps>();
    const { push, readOnly, passwordHelpNotice } = props;
    const vapidPublicKey = push && !push.paused && !readOnly ? push.vapidPublicKey : null;
    // Nothing is asked over writing or a talk, beside a warning about the account, or where PushPrompt stands.
    const fits = !chrome.form && !chrome.compose && !chrome.conversation && !passwordHelpNotice && !url.startsWith('/notifications');

    useEffect(() => {
        if (vapidPublicKey === null || !fits || !isStandalone() || permissionState() !== 'default' || isDismissed() || isAnswered()) {
            return;
        }
        const left = new AbortController();
        const ask = async (failed: boolean) => {
            await confirm({
                title: failed ? t('Something went wrong. Please try again.') : t('Get notifications on this device?'),
                description: [
                    ...(failed ? [] : [t('What is new reaches you even while this app is closed.')]),
                    t('You can also turn this on later, on the Notifications page.'),
                ].join('\n'),
                whole: true,
                confirmLabel: t('Get notifications'),
                cancelLabel: t('Not now'),
                signal: left.signal,
                onConfirm: () => {
                    void subscribeThisDevice(vapidPublicKey).then((result) => {
                        if (result === 'error' && !left.signal.aborted) {
                            void ask(true);
                        }
                    });
                },
            });
            // Taken down by a move to another page, it was not answered.
            if (!left.signal.aborted) {
                keepAnswer();
            }
        };
        void ask(false);

        return () => left.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- t and confirm are new on every render, and would ask again.
    }, [vapidPublicKey, fits]);

    return null;
}
