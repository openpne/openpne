import { usePage } from '@inertiajs/react';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';
import { useRelativeRefresh } from '@/lib/use-relative-refresh';
import { useSiteDay } from '@/lib/use-site-day';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** Which shape a displayed instant takes (docs/internals/datetime.md, "Shapes"). */
export type TimestampPreset = 'absolute' | 'listStamp' | 'relative' | 'clockTime';

/**
 * The hover title is a mouse-only convenience: `title` on a non-interactive element reaches neither
 * the keyboard nor assistive technology, so anything a reader needs in order to act belongs in the
 * visible text or in `dateTime`.
 *
 * `outOfCopy` draws the text as generated content, which no selection picks up. `select-none` would
 * leave it out too, but Chromium then starts no selection from a press on it.
 */
export function Timestamp({ at, preset, className, outOfCopy = false }: { at: string; preset: TimestampPreset; className?: string; outOfCopy?: boolean }) {
    const date = useDateFormat();
    // One reading of the clock for both the text and the deadline: two can straddle a boundary,
    // leaving the timer waiting for the one the text has already passed.
    const now = new Date();

    // Subscribed for every preset because a hook cannot be conditional: the day-relative shapes have
    // to be re-read when the site's day turns over, and an absolute one re-renders to the same string.
    useSiteDay(usePage<PageProps>().props.timezone);
    // Only a relative stamp has a boundary of its own to wait for; null keeps a page of list stamps
    // from holding a timer each.
    useRelativeRefresh(preset === 'relative' ? date.relativeDeadline(at, now) : null);

    // A lookup rather than a chain of ternaries: a record over the union has to name every preset or
    // it does not compile, where a catch-all chain let a new one fall through to `absolute`.
    const text = {
        absolute: () => date.absolute(at),
        listStamp: () => date.listStamp(at),
        relative: () => date.relative(at, now),
        clockTime: () => date.clockTime(at),
    }[preset]();

    const title = preset === 'absolute' ? undefined : date.exact(at);

    if (outOfCopy) {
        return <time dateTime={at} title={title} data-text={text} className={cn('before:content-[attr(data-text)]', className)} />;
    }

    return (
        <time dateTime={at} title={title} className={className}>
            {text}
        </time>
    );
}

/**
 * Separate from {@link Timestamp} so the two cannot be swapped: rendering a civil date as an instant
 * shifts it a day for viewers west of the site (docs/internals/datetime.md, "Shapes"). `time` is the
 * `H:i` of an event's start, on the site's clock.
 */
export function CivilDate({ value, time = null, weekday = false, className }: { value: string; time?: string | null; weekday?: boolean; className?: string }) {
    const date = useDateFormat();

    return (
        <time dateTime={time ? `${value}T${time}` : value} className={className}>
            {date.civilDate(value, weekday)}
            {time && ` ${time}`}
            {time && <SiteZone at={`${value}T${time}`} />}
        </time>
    );
}

/**
 * The site's zone after a time a reader acts on, shown only where their device keeps another clock
 * (docs/internals/datetime.md, "Naming the zone").
 */
export function SiteZone({ at }: { at: string }) {
    return inZone(useDateFormat().zoneName(at));
}

/** For a time that goes inside a translated sentence. */
export function inZone(zone: string | null): string {
    return zone === null ? '' : ` (${zone})`;
}

/** What a field for a time says beneath it: the clock that what is typed is read on, where the device keeps another. */
export function useSiteZoneHint(at: string): string | undefined {
    const t = useT();
    const zone = useDateFormat().zoneName(at || new Date().toISOString());

    return zone === null ? undefined : t('Enter this in :zone.', { zone });
}
