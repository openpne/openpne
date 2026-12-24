import { Bell, BellOff, Check } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItemIndicator,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { xsrfHeader } from '@/lib/csrf';
import { raiseHttpFailure, raiseUnanswered } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { requestUnreadRefresh } from '@/lib/unread-refresh';

const SPOKEN_MS = 3000;

/** A member's own choice for one room, or null while it follows their notification settings. */
export type TalkNotifyLevel = 'all' | 'mentions' | 'none';

const FOLLOW = 'follow';

/**
 * One room's notifications (docs/internals/group-talk.md, "One room's notifications"), on its talk
 * screen and in the list of the notification settings.
 */
export function TalkNotifyMenu({ groupId, name, level: pageLevel, newMessagesNotified, onSaved }: {
    groupId: number;
    /** The room, where the page does not say which one this is for. */
    name?: string;
    level: TalkNotifyLevel | null;
    /** What following the settings comes to now; left out where the page does not know. */
    newMessagesNotified?: boolean;
    /** Reads the page's own props again. */
    onSaved: () => void;
}) {
    const t = useT();
    const id = useId();
    const trigger = useRef<HTMLButtonElement>(null);
    const [saving, setSaving] = useState(false);
    // What was saved leads until the page has read it again, which may be late or fail.
    const [saved, setSaved] = useState<{ level: TalkNotifyLevel | null } | null>(null);
    if (saved !== null && saved.level === pageLevel) {
        setSaved(null);
    }
    const level = saved === null ? pageLevel : saved.level;
    const [spoken, setSpoken] = useState<string | null>(null);
    const spokenTimer = useRef<number | null>(null);

    // A line still pending when the room is left must not set state on an unmounted control.
    useEffect(() => () => {
        if (spokenTimer.current !== null) {
            window.clearTimeout(spokenTimer.current);
        }
    }, []);

    const speak = (line: string) => {
        if (spokenTimer.current !== null) {
            window.clearTimeout(spokenTimer.current);
        }
        setSpoken(line);
        spokenTimer.current = window.setTimeout(() => {
            setSpoken(null);
            spokenTimer.current = null;
        }, SPOKEN_MS);
    };

    const options: { value: TalkNotifyLevel | typeof FOLLOW; label: string; description: string | null }[] = [
        {
            value: FOLLOW,
            label: t('As in your notification settings'),
            description: newMessagesNotified === undefined
                ? null
                : newMessagesNotified
                    ? t('Follows your notification settings, which now notify you of new messages.')
                    : t('Follows your notification settings, which now do not notify you of new messages.'),
        },
        { value: 'all', label: t('Every message'), description: t('Every message here is notified, whatever your notification settings say.') },
        { value: 'mentions', label: t('Only mentions'), description: t('You are notified only when mentioned, and this %community% is not counted in the badge.') },
        { value: 'none', label: t('None'), description: t('Nothing is notified, not even a mention, and this %community% is not counted in the badge.') },
    ];
    const chosen = level ?? FOLLOW;
    const Icon = level === 'mentions' || level === 'none' ? BellOff : Bell;
    const label = level === null ? t('Notifications') : t('Notifications: :level', { level: options.find((option) => option.value === level)?.label ?? '' });

    const choose = async (value: TalkNotifyLevel | typeof FOLLOW) => {
        if (saving || value === chosen) {
            return;
        }
        const next = value === FOLLOW ? null : value;
        setSaving(true);
        try {
            const response = await fetch(`/groups/${groupId}/talk/notify`, {
                method: 'POST',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json', Accept: 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ level: next }),
            });

            if (response.ok) {
                setSaved({ level: next });
                onSaved();
                requestUnreadRefresh();
                speak(t('Settings updated.'));
            } else {
                raiseHttpFailure(response.status, trigger.current);
            }
        } catch {
            raiseUnanswered(trigger.current);
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="flex items-center justify-end gap-3">
            {/* In the tree whether or not it has words, so the change is what is announced. */}
            <p aria-live="polite" className="text-sm text-muted-foreground">
                {spoken}
            </p>
            {/* Non-modal, as InputMethodMenu: it closes on the pick. */}
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild>
                    <button
                        ref={trigger}
                        type="button"
                        aria-label={name === undefined ? undefined : `${name} ${label}`}
                        aria-busy={saving || undefined}
                        className="inline-flex min-h-6 shrink-0 items-center gap-1 rounded-md text-sm text-link outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:min-h-11"
                    >
                        <Icon className="size-4" aria-hidden />
                        {label}
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-80 max-w-[calc(100vw-2rem)]">
                    <DropdownMenuLabel>{t('Notifications of this %community%')}</DropdownMenuLabel>
                    <DropdownMenuRadioGroup value={chosen} onValueChange={(next) => void choose(next as TalkNotifyLevel | typeof FOLLOW)}>
                        {options.map((option) => (
                            <DropdownMenuRadioItem
                                key={option.value}
                                value={option.value}
                                aria-label={option.label}
                                aria-describedby={option.description === null ? undefined : `${id}-${option.value}`}
                            >
                                <span className="mt-0.5 flex size-4 shrink-0 items-center justify-center text-selected">
                                    <DropdownMenuItemIndicator>
                                        <Check className="size-4" />
                                    </DropdownMenuItemIndicator>
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block">{option.label}</span>
                                    {option.description !== null && (
                                        <span id={`${id}-${option.value}`} className="mt-0.5 block text-xs text-muted-foreground">
                                            {option.description}
                                        </span>
                                    )}
                                </span>
                            </DropdownMenuRadioItem>
                        ))}
                    </DropdownMenuRadioGroup>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}
