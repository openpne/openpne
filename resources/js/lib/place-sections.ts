import type { ComponentType } from 'react';
import { LayoutGrid } from 'lucide-react';
import { CONTENT_KINDS } from './content-kinds.ts';
import type { ChromeLabel, ChromeScope } from './member-chrome.ts';
import type { FeatureKey } from '@/types';

// Named `t` so the i18n scanner, which recognizes keys wrapped by a `t` call, sees the label keys.
const t = (key: string): ChromeLabel => ({ key });

type Icon = ComponentType<{ className?: string; strokeWidth?: number; 'aria-hidden'?: boolean }>;

/** A place's top stands in no section: it names the place in its own hero, not in the header. */
export type GroupSection = 'talk' | 'calendar' | 'topic' | 'event' | 'photo' | 'words' | 'members';

/** A conversation with a member stands in none of their sections, so its scope carries null. */
export type MemberSection = 'diary' | 'timeline' | 'groups' | 'friends';

/** The boards of a group the viewer may open, each already folded with its unit's switch (GroupPlace::openSections). */
export interface GroupOpenSections {
    talk: boolean;
    calendar: boolean;
    topic: boolean;
    event: boolean;
}

interface PlaceSectionEntry<K extends string> {
    key: K | 'top';
    icon: Icon;
    label: ChromeLabel;
    href: (id: number) => string;
    /** The component of the section's own list: the one screen whose tile is the page itself. */
    index?: string;
    feature?: FeatureKey;
}

// The top's grid names no kind, so it is not read from CONTENT_KINDS (docs/internals/modern-frame.md, "Content kinds").
const TOP = { key: 'top', icon: LayoutGrid, label: t('Top page') } as const;

const GROUP_SECTIONS: PlaceSectionEntry<GroupSection>[] = [
    { ...TOP, href: (id) => `/groups/${id}` },
    { key: 'talk', icon: CONTENT_KINDS.talk.icon, label: t('Talk'), href: (id) => `/groups/${id}/talk`, index: 'group/talk/index' },
    { key: 'calendar', icon: CONTENT_KINDS.calendar.icon, label: t('Calendar'), href: (id) => `/groups/${id}/calendar`, index: 'group/calendar/index' },
    { key: 'topic', icon: CONTENT_KINDS.topic.icon, label: t('%Topics%'), href: (id) => `/groups/${id}/topics`, index: 'group/topic/index' },
    { key: 'event', icon: CONTENT_KINDS.event.icon, label: t('Events'), href: (id) => `/groups/${id}/events`, index: 'group/event/index' },
    { key: 'photo', icon: CONTENT_KINDS.photo.icon, label: t('Photos'), href: (id) => `/groups/${id}/photos`, index: 'group/photos' },
    { key: 'words', icon: CONTENT_KINDS.words.icon, label: t('%Community% words'), href: (id) => `/groups/${id}/words`, index: 'group/words' },
    { key: 'members', icon: CONTENT_KINDS.member.icon, label: t('Members'), href: (id) => `/groups/${id}/members`, index: 'community/members' },
];

const MEMBER_SECTIONS: PlaceSectionEntry<MemberSection>[] = [
    { ...TOP, href: (id) => `/member/${id}` },
    { key: 'diary', icon: CONTENT_KINDS.diary.icon, label: t('%Diaries%'), href: (id) => `/diary/listMember/${id}`, index: 'diary/list', feature: 'diary' },
    { key: 'timeline', icon: CONTENT_KINDS.timeline.icon, label: t('%Activity%'), href: (id) => `/member/${id}/timeline`, index: 'timeline/member', feature: 'timeline' },
    { key: 'groups', icon: CONTENT_KINDS.group.icon, label: t('%Communities%'), href: (id) => `/groups/mine?id=${id}`, index: 'community/list', feature: 'group' },
    { key: 'friends', icon: CONTENT_KINDS.member.icon, label: t('%Friends%'), href: (id) => `/friend/list?id=${id}`, index: 'friend/list', feature: 'friend' },
];

export interface PlaceSectionItem {
    key: string;
    icon: Icon;
    label: ChromeLabel;
    href: string;
    /** `aria-current`: `page` on the section's own list, `true` deeper inside the section, absent elsewhere. */
    current?: 'page' | 'true';
}

/** The sections the viewer may open, in the table's order. */
export function placeSections(scope: ChromeScope, component: string, enabled: Record<FeatureKey, boolean>): PlaceSectionItem[] {
    const entries: PlaceSectionEntry<string>[] =
        scope.kind === 'group'
            ? GROUP_SECTIONS.filter(({ key }) => key === 'top' || key === 'members' || (key === 'photo' ? scope.open.talk || scope.open.topic || scope.open.event : scope.open[key === 'words' ? 'talk' : key]))
            : MEMBER_SECTIONS.filter(({ feature }) => feature === undefined || enabled[feature]);

    return entries.map(({ key, icon, label, href, index }) => ({
        key,
        icon,
        label,
        href: href(scope.id),
        current: key !== scope.section ? undefined : component === index ? 'page' : 'true',
    }));
}
