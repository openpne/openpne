import { Link, router, usePage } from '@inertiajs/react';
import { Bell, BellOff, Check } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuItemIndicator,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tip } from '@/components/ui/tooltip';
import { Button } from '@/components/ui/button';
import { BAR_CONTROL } from '@/components/nav-drawer';
import { xsrfHeader } from '@/lib/csrf';
import { DESK_QUERY } from '@/lib/desk-query';
import { raiseHttpFailure, raiseUnanswered } from '@/lib/http-exception';
import { useT } from '@/lib/i18n';
import { requestUnreadRefresh } from '@/lib/unread-refresh';
import { cn } from '@/lib/utils';
import { TalkNoticeForecast, type TalkNotice } from '@/components/talk-notice-forecast';
import type { PageProps } from '@/types';

const SPOKEN_MS = 3000;

/** A member's own choice for one room, or null while it follows their notification settings. */
export type TalkNotifyLevel = 'all' | 'mentions' | 'none';

const FOLLOW = 'follow';

/** The room's notifications in the bar over its talk, which stays in sight where the talk opens: at its foot. */
export function TalkNotifyInBar({ look }: { look: 'phone' | 'desk' }) {
    const { group, notifyLevel, newMessagesNotified } = usePage<PageProps & { group: { id: number }; notifyLevel: TalkNotifyLevel | null; newMessagesNotified: boolean }>().props;

    return (
        <TalkNotifyMenu
            // The bar outlives the visit from one room to the next.
            key={group.id}
            groupId={group.id}
            level={notifyLevel}
            newMessagesNotified={newMessagesNotified}
            onSaved={() => router.reload({ only: ['notifyLevel', 'newMessagesNotified'] })}
            look={look}
        />
    );
}

/**
 * One room's notifications (docs/internals/group-talk.md, "One room's notifications"), in the bar of its
 * talk and in the list of the notification settings.
 */
export function TalkNotifyMenu({ groupId, name, level: pageLevel, newMessagesNotified, onSaved, look = 'line' }: {
    groupId: number;
    /** The room, where the page does not say which one this is for. */
    name?: string;
    level: TalkNotifyLevel | null;
    /** What following the settings comes to now; left out where the page does not know. */
    newMessagesNotified?: boolean;
    /** Reads the page's own props again. */
    onSaved: () => void;
    /** `phone` is the icon alone, `desk` the bar's other text controls. */
    look?: 'line' | 'phone' | 'desk';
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

    const [open, setOpen] = useState(false);
    const [notices, setNotices] = useState<TalkNotice[] | null>(null);
    // Asked anew at each opening: the settings it follows are changed on other pages too.
    useEffect(() => {
        if (!open) {
            return;
        }
        const asked = new AbortController();
        fetch(`/groups/${groupId}/talk/notify`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: asked.signal })
            .then(async (response) => (response.ok ? ((await response.json()) as { notices: TalkNotice[] }).notices : null))
            .then(setNotices)
            // The menu is whole without it.
            .catch(() => {});

        return () => {
            asked.abort();
            setNotices(null);
        };
    }, [open, groupId]);

    // The phone's bar and the desk's each hold one, and only one of them is there to hang from.
    useEffect(() => {
        if (!open || look === 'line' || typeof window.matchMedia !== 'function') {
            return;
        }
        const query = window.matchMedia(DESK_QUERY);
        const close = () => setOpen(false);
        query.addEventListener('change', close);

        return () => query.removeEventListener('change', close);
    }, [open, look]);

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
        { value: 'mentions', label: t('Only mentions and replies'), description: t('You are notified only when mentioned or replied to, and this %community% is not counted in the badge.') },
        { value: 'none', label: t('None'), description: t('Nothing is notified, not even a mention or a reply, and this %community% is not counted in the badge.') },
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
        <div className={look === 'line' ? 'flex items-center justify-end gap-3' : 'relative shrink-0'}>
            {/* In the tree whether or not it has words, so the change is what is announced. */}
            <p
                aria-live="polite"
                className={cn('text-sm text-muted-foreground', look !== 'line' && spoken !== null && 'absolute top-full right-0 mt-2 rounded-lg border border-border bg-card px-3 py-2 whitespace-nowrap shadow-md')}
            >
                {spoken}
            </p>
            {/* Non-modal, as InputMethodMenu: it closes on the pick. */}
            <DropdownMenu modal={false} open={open} onOpenChange={setOpen}>
                {look === 'phone' ? (
                    // Its panel would stand on the line that says it is saved.
                    <Tip label={label} silent={spoken !== null}>
                        <DropdownMenuTrigger asChild>
                            <button ref={trigger} type="button" data-talk-notify aria-busy={saving || undefined} className={BAR_CONTROL}>
                                <Icon className="size-6" aria-hidden />
                            </button>
                        </DropdownMenuTrigger>
                    </Tip>
                ) : look === 'desk' ? (
                    <DropdownMenuTrigger asChild>
                        <Button ref={trigger} data-talk-notify variant="ghost" tone="muted" size="sm" className="min-h-8" aria-busy={saving || undefined}>
                            <Icon className="size-4" aria-hidden />
                            {label}
                        </Button>
                    </DropdownMenuTrigger>
                ) : (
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
                )}
                <DropdownMenuContent
                    align="end"
                    collisionPadding={12}
                    onCloseAutoFocus={(event) => {
                        // Hidden across `lg`, the button hands the focus to its other copy.
                        if (trigger.current?.offsetParent === null) {
                            event.preventDefault();
                            [...document.querySelectorAll<HTMLElement>('[data-talk-notify]')].find((other) => other.offsetParent !== null)?.focus();
                        }
                    }}
                    className="max-h-(--radix-dropdown-menu-content-available-height) w-80 max-w-[calc(100vw-2rem)] overflow-y-auto"
                >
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
                    {notices !== null && (
                        <>
                            <DropdownMenuSeparator />
                            <TalkNoticeForecast id={`${id}-forecast`} notices={notices} />
                            {look !== 'line' && (
                                <DropdownMenuItem asChild>
                                    <Link href="/member/config/notifications" aria-describedby={`${id}-forecast`}>{t('Notification settings')}</Link>
                                </DropdownMenuItem>
                            )}
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}
