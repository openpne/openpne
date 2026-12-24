import { Link } from '@inertiajs/react';
import { Camera, PenLine, Users, X, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { List, ListRow, Panel, stretchedLink } from '@/components/ui/surface';
import { Tip } from '@/components/ui/tooltip';
import { xsrfHeader } from '@/lib/csrf';
import { useT } from '@/lib/i18n';

export type FirstStep = 'picture' | 'introduction' | 'group';

const STEPS: Record<FirstStep, { href: string; label: string; icon: LucideIcon }> = {
    picture: { href: '/member/avatar', label: 'Choose a profile image', icon: Camera },
    introduction: { href: '/member/edit/profile', label: 'Write a self-introduction', icon: PenLine },
    group: { href: '/groups', label: 'Join a %community%', icon: Users },
};

/** What a new member has yet to do. A refused dismissal shows the card once more next time. */
export function FirstStepsCard({ steps }: { steps: FirstStep[] }) {
    const t = useT();
    const [dismissed, setDismissed] = useState(false);

    if (dismissed || steps.length === 0) {
        return null;
    }

    const dismiss = () => {
        setDismissed(true);
        void fetch('/member/config/first-steps', {
            method: 'POST',
            headers: { Accept: 'application/json', ...xsrfHeader() },
            credentials: 'same-origin',
        }).catch(() => undefined);
    };

    return (
        <Panel
            flush
            title={t('First steps')}
            right={
                <Tip label={t('Dismiss')}>
                    <button
                        type="button"
                        onClick={dismiss}
                        className="-my-2 -mr-2 flex size-11 shrink-0 items-center justify-center rounded text-muted-foreground hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <X className="size-4" aria-hidden />
                    </button>
                </Tip>
            }
        >
            <List>
                {steps.map((step) => {
                    const { href, label, icon: Icon } = STEPS[step];

                    return (
                        <ListRow key={step} rowLink chevron>
                            <Icon className="size-5 shrink-0 text-muted-foreground" aria-hidden />
                            <span className="min-w-0 flex-1 text-sm text-foreground">
                                <Link href={href} className={stretchedLink}>
                                    {t(label)}
                                </Link>
                            </span>
                        </ListRow>
                    );
                })}
            </List>
        </Panel>
    );
}
