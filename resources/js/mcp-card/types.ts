/** What the card reads of the tools' answers; the whole shapes are the outputSchema of each tool. */
export interface PollAnswer {
    pollId: number;
    question: string;
    multiple: boolean;
    showsNames: boolean;
    closesAt: string | null;
    ended: boolean;
    voterCount: number;
    place: string;
    options: { optionId: number; label: string; count: number; mine: boolean; voters?: { name: string }[] | null }[];
}

export interface EventLine {
    eventId: number;
    title: string;
    date: string;
    startTime: string | null;
    place: string | null;
    participating: boolean;
    waiting?: boolean;
}

/** An event as list-events gives it, or read-event with the slots. */
export interface EventAnswer extends EventLine {
    groupName: string;
    dateNote: string | null;
    applicationDeadline: string | null;
    deadlinePassed: boolean;
    ended: boolean;
    capacity: number | null;
    waitingList: boolean;
    participantCount: number;
    hasSlots?: boolean;
    slots?: { slotId: number; name: string; capacity: number | null; participantCount: number; waitingCount: number }[];
    slotId?: number | null;
    waitingPosition?: number | null;
    waitingCount?: number;
}

export interface CalendarEntry {
    title: string;
    startTime: string | null;
    endTime: string | null;
    place: string | null;
    days: string[];
}

/** CardNote in PHP. */
export interface Note {
    site: string;
    locale: string;
    timezone: string;
    at: string;
    votes?: number[];
    joins?: number[];
    waitingSlotId?: number | null;
}
