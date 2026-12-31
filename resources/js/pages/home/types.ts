import type { GridImage } from '@/components/image-grid';
import type { MentionEntity } from '@/lib/entity-split';
import type { PersonTile, PageProps } from '@/types';
import type { CommunityActivityEntry } from '../community/activity-row';
import type { MemberRef } from '../community/types';
import type { HomeGroup } from '@/components/sections/group-grid';
import type { HomeBlock } from './home-blocks';
import type { IssueMonth } from './issue-months';
import type { SiteNoticeBody } from './site-notice';
import type { TodaysBirthdays } from './birthdays';
import type { IdentityColor } from '@/components/sections/identity-visual';

export interface IssueRef {
    /** The site's calendar day the issue covers, `Y-m-d` — a civil date, never an instant. */
    date: string;
    number: number;
    href: string;
}

export interface BoardScope {
    id: number;
    name: string;
    imageUrl: string | null;
    color: IdentityColor | null;
}

/**
 * Never a body: the block is a way in (docs/internals/home-issues.md, "Rendering"). `kind` names the
 * story in its mark and is not a shape switch.
 */
export interface IssueStory {
    kind: 'diary' | 'timeline' | 'topic' | 'event';
    id: number;
    href: string;
    /** A post has no title, so this is the line its author opened with. */
    headline: string;
    /** The lead of the body, plain text and already cut; empty when there is nothing after the
     *  headline. Not markup and not a link — a URL in it reads as the text it is. */
    dek: string;
    /** Null for a withdrawn member, drawn with the established label. */
    author: MemberRef | null;
    /** The group a board entry was posted in; null on a diary or a post. */
    group: BoardScope | null;
    createdAt: string;
    /** Comments, or replies on a post — one number, whichever the kind counts. */
    commentCount: number;
    /** The first picture posted with it. Null is what decides the block's shape, not a missing key. */
    image: GridImage | null;
}

/**
 * One message of a talk excerpt, in the stream's own shape minus what belongs to a live room: no
 * cursor, no reactions, nothing about what the reader may do. `author` is null for a withdrawn
 * member, drawn with the established label.
 */
export interface TalkExcerptMessage {
    id: number;
    author: MemberRef | null;
    body: string;
    /** @mention ranges over the body, ascending and non-overlapping — what EntityText walks. */
    mentions: MentionEntity[];
    createdAt: string;
    /** What was posted with it, gated per file server-side. */
    images: GridImage[];
}

export interface TalkBurst {
    group: BoardScope;
    count: number;
    /** The last messages of the run, oldest first — the excerpt, not a summary of it. */
    messages: TalkExcerptMessage[];
    href: string;
}

export interface UpcomingEvent extends CommunityActivityEntry {
    /** `Y-m-d` civil date, no instant — format as a civil date, never as an instant. */
    openDate: string;
}

/**
 * Every optional section key is absent when it is empty, never `[]`, so nothing has to decide what
 * an empty list means on screen.
 */
export interface Issue extends IssueRef {
    /** The month page the issue is listed on. */
    monthHref: string;
    /** The days what this reader is shown was born on, `Y-m-d` each — narrower than the window when
     *  days in it were quiet, and never outside it. What the band names. */
    bornDays: { from: string; to: string };
    /** The instants the issue was drawn from, `(from, to]`. What the colophon states. */
    window: { from: string; to: string };
    /** Whether the page is showing the freshest issue there could be, by the 06:00 day rather than
     *  the calendar's. */
    isCurrent: boolean;
    /** Ranks 1–8, in order: the lead, then the seconds, then the rest. Absent once every story the
     *  issue featured has been taken down or narrowed — the rest of the issue still stands, so it is
     *  a missing key, not a missing issue. */
    stories?: IssueStory[];
    talkBursts?: TalkBurst[];
    newcomers?: PersonTile[];
    newGroups?: HomeGroup[];
    upcomingEvents?: UpcomingEvent[];
}

/** The issue page's own props: `home/issue` at `/` and `home/archive` at a dated URL share them. */
export interface IssuePageProps extends PageProps {
    /** Null only while no issue has ever been published. */
    issue: Issue | null;
    /** The front page's alone, and there only while `issue` is null: read live, newest first, each key
     *  absent when it is empty as an issue's are. */
    recent?: Pick<Issue, 'stories' | 'talkBursts'>;
    prev: IssueRef | null;
    /** Always null on the current issue — there is nothing after it yet. */
    next: IssueRef | null;
    /** The order the site chose. */
    blocks?: HomeBlock[];
    /** The front page's alone, and null there on a day with none; not part of the issue. */
    birthdays?: TodaysBirthdays | null;
    /** The same: null outside the days around New Year. */
    yearReview?: YearReviewInvitation | null;
    /** Null unless this page is the one `/` serves; a past day's page sends null too. */
    notice: SiteNoticeBody | null;
    /** A past day's page alone: the issues of its month, for the band's calendar. */
    monthDays?: IssueRef[];
}

export interface MonthRef {
    year: number;
    month: number;
    href: string;
}

/** A story of the day, as much of it as a line draws: the way in, never the body. */
export interface DayStory {
    kind: IssueStory['kind'];
    href: string;
    headline: string;
    /** Comments, or replies on a post. */
    responses: number;
    groupName: string | null;
}

/** A room of the day, drawn by what was last said in it over the issue's stretch. */
export interface DayTalk {
    kind: 'talk';
    /** The message the line was taken from, in its room. */
    href: string;
    group: BoardScope;
    /** Null for a withdrawn member, drawn with the established label. */
    speaker: MemberRef | null;
    /** Empty when the message had no words and no picture the reader may have. */
    line: string;
    count: number;
    /** The message's first picture that passed its gate; never the group's own image. */
    image: GridImage | null;
}

export type DayItem = DayStory | DayTalk;

/** Read live, of what the reader may still see (docs/internals/home-issues.md, "The month page"). */
export interface DaySummary extends IssueRef {
    /** As the issue's own, but from a room's last message and the first three names alone, so a stretch can be narrower. */
    bornDays: { from: string; to: string };
    /** Up to three; empty when nothing the day featured is left for this reader. */
    items: DayItem[];
    /** The stories and rooms that are left and not shown. */
    more: number;
    newcomers: PersonTile[];
    newGroups: HomeGroup[];
}

export interface IssuesPageProps extends PageProps {
    /** Null only while no issue has ever been published. */
    month: MonthRef | null;
    /** The nearest months that have an issue, which need not be the adjacent ones. */
    prev: MonthRef | null;
    next: MonthRef | null;
    /** Newest first. */
    days: DaySummary[];
    /** Every month that holds an issue, with how many: what exists, not what this reader may see. */
    months: IssueMonth[];
}

/** The way in to the review of a year, on the front page. */
export interface YearReviewInvitation {
    year: number;
    href: string;
    /** At most one of a month, in the order of the year. */
    images: GridImage[];
}

/** What a message of talk is read with: the one it answers, `before` it, or what was said to it. */
export interface TalkLine {
    id: number;
    author: MemberRef;
    text: string;
    before: boolean;
}

export interface YearStory extends Omit<IssueStory, 'kind'> {
    kind: IssueStory['kind'] | 'talk';
    /** A message of talk alone has these three. */
    images?: GridImage[];
    lines?: TalkLine[];
    /** Pictures and no words: the headline only names the link. */
    wordless?: boolean;
    /** The day it is told under, `Y-m-d`: an event's is the day it was held. */
    day: string;
    /** The story's kind as the server names it. */
    source: string;
    /** The one of its month that is drawn large. */
    leads: boolean;
    mayOmit: boolean;
    /** Taken off the page; sent only to who may put it back. */
    omitted: boolean;
}

export interface YearPageProps extends PageProps {
    year: number;
    /** The month the address asks for. */
    month: number | null;
    canPostToTimeline: boolean;
    /** Of what every member may read, whoever asks. */
    counts: { diaries: number; events: number; talk: number; newMembers: number; newGroups: number };
    /** January first; a month with nothing is not there. */
    months: { month: number; stories: YearStory[] }[];
}
