import { usePage } from '@inertiajs/react';
import {
    civilDaysAgo,
    type DateFormatContext,
    formatAbsolute,
    formatCivilDate,
    formatCivilDaySpan,
    formatCivilMonth,
    formatCivilMonthDay,
    formatCivilMonthShort,
    formatClockTime,
    formatDayLabel,
    formatExact,
    formatListStamp,
    formatWeekday,
    relativeDeadline,
    relativeParts,
    siteCurrentYear,
    siteDay,
    siteDayOffset,
    siteHour,
    siteZoneName,
} from '@/lib/date';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

/**
 * A hook rather than module state, because the locale can change without a full page load and a
 * stale one would render dates in one language beside a UI in another. Deliberately not memoized:
 * the relative label needs the translator, which is a fresh closure every render.
 */
export function useDateFormat(): {
    absolute: (iso: string) => string;
    listStamp: (iso: string) => string;
    clockTime: (iso: string) => string;
    relative: (iso: string, now?: Date) => string;
    relativeDeadline: (iso: string, now?: Date) => number | null;
    /** The site's calendar day for an instant, as `Y-m-d`; null when the value is not a date. */
    siteDay: (iso: string) => string | null;
    siteHour: (at: Date) => number;
    dayHeading: (iso: string, now?: Date) => string;
    dayHeadingTitle: (iso: string) => string;
    civilDate: (value: string, weekday?: boolean) => string;
    civilMonthDay: (value: string, weekday?: boolean) => string;
    /** Under a heading of `year`, which only a day of another one has to name. */
    civilDayUnder: (value: string, year: string) => string;
    civilDaySpan: (from: string, to: string) => { from: string; to: string };
    /** 1 for the site's yesterday; null when the value is not a date. */
    civilDaysAgo: (value: string, now?: Date) => number | null;
    civilMonth: (year: number, month: number) => string;
    civilMonthShort: (month: number) => string;
    /** `weekday` counts from Sunday, 0 to 6. */
    weekday: (weekday: number, width?: 'short' | 'long') => string;
    exact: (iso: string) => string;
    /** The site's zone by name, or null where the reader's device keeps the same clock then. */
    zoneName: (at: string) => string | null;
    currentYear: () => number;
} {
    const { locale, timezone } = usePage<PageProps>().props;
    const t = useT();
    const context: DateFormatContext = { locale, timeZone: timezone };

    return {
        absolute: (iso) => formatAbsolute(iso, context),
        listStamp: (iso) => formatListStamp(iso, context),
        clockTime: (iso) => formatClockTime(iso, context),
        relative: (iso, now) => relativeLabel(iso, context, t, now),
        relativeDeadline: (iso, now) => relativeDeadline(iso, context.timeZone, now),
        siteDay: (iso) => siteDay(iso, context.timeZone),
        siteHour: (at) => siteHour(at, context.timeZone),
        dayHeading: (iso, now) => dayHeadingLabel(iso, context, t, now),
        // Through the civil-date formatter rather than a shape of its own, year included: a title
        // exists to say what the visible text left out.
        dayHeadingTitle: (iso) => {
            const day = siteDay(iso, context.timeZone);

            return day === null ? '' : formatCivilDate(day, context, true);
        },
        civilDate: (value, weekday) => formatCivilDate(value, context, weekday),
        civilMonthDay: (value, weekday) => formatCivilMonthDay(value, context, weekday),
        civilDayUnder: (value, year) => formatCivilMonthDay(value, context, true, new Date(`${year}-07-01T00:00:00Z`)),
        civilDaySpan: (from, to) => formatCivilDaySpan(from, to, context),
        civilDaysAgo: (value, now) => civilDaysAgo(value, context.timeZone, now),
        civilMonth: (year, month) => formatCivilMonth(year, month, context),
        civilMonthShort: (month) => formatCivilMonthShort(month, context),
        weekday: (weekday, width) => formatWeekday(weekday, context, width),
        exact: (iso) => formatExact(iso, context),
        zoneName: (at) => siteZoneName(at, context),
        currentYear: () => siteCurrentYear(context),
    };
}

/**
 * Only today and yesterday become words: past that the reader is placing the day on a calendar rather
 * than against now, and {@link formatDayLabel} writes it out with the weekday.
 */
function dayHeadingLabel(iso: string, context: DateFormatContext, t: (key: string) => string, now?: Date): string {
    switch (siteDayOffset(iso, context.timeZone, now)) {
        case 0:
            return t('Today');
        case 1:
            return t('Yesterday');
        default:
            return formatDayLabel(iso, context, now);
    }
}

/**
 * Singular and plural are separate keys rather than one `:count` key, because English needs "a minute
 * ago" and only the string form of `t` is exposed. Every key is a literal here so the translation
 * scanner can find it.
 */
function relativeLabel(
    iso: string,
    context: DateFormatContext,
    t: (key: string, replacements?: Record<string, number>) => string,
    now?: Date,
): string {
    const parts = relativeParts(iso, context.timeZone, now);

    if (parts === null) {
        return formatListStamp(iso, context);
    }

    switch (parts.unit) {
        case 'now':
            return t('Just now');
        case 'minute':
            return parts.count === 1 ? t('A minute ago') : t(':count minutes ago', { count: parts.count });
        case 'hour':
            return parts.count === 1 ? t('An hour ago') : t(':count hours ago', { count: parts.count });
        case 'day':
            return parts.count === 1 ? t('A day ago') : t(':count days ago', { count: parts.count });
    }
}
