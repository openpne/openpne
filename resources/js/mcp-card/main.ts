import { headcountPhrase, morePhrase } from '../lib/count-phrase';
import { formatAbsolute, formatCivilDate } from '../lib/date';
import { connect, type Bridge, type HostContext, type ToolResult } from './bridge';
import type { CalendarEntry, EventAnswer, EventLine, Note, PollAnswer } from './types';

/**
 * A poll, an event, or a list of them, drawn in the window of an AI client (docs/internals/mcp.md, "Cards").
 * What members wrote only ever becomes text here, never markup.
 */
const NOTE = 'jp.openpne/card';
/** After this an answer is asked for again before it is drawn: it is one of an old conversation. */
const STALE_MS = 2 * 60 * 1000;
/** Rows of a list drawn at first, as the card stands in the middle of a talk with the AI. */
const ROWS = 8;
const NAMES = 5;

const root = document.getElementById('card')!;
const texts = JSON.parse(document.getElementById('texts')!.textContent) as Record<string, Record<string, string>>;

let bridge: Bridge | null = null;
let note: Note | null = null;
let hostLocale = 'en';
let input: Record<string, unknown> = {};

const language = () => note?.locale ?? hostLocale;
const t = (key: string, replacements: Record<string, string | number> = {}): string =>
    (texts[language()]?.[key] ?? key).replace(/:([a-z]+)/g, (full, name: string) => String(replacements[name] ?? full));

type Child = Node | string | null | false;

function el<K extends keyof HTMLElementTagNameMap>(tag: K, className = '', ...children: Child[]): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    if (className !== '') {
        node.className = className;
    }
    node.append(...children.filter((child): child is Node | string => child !== null && child !== false && child !== ''));

    return node;
}

function button(label: string, className: string, press: () => void): HTMLButtonElement {
    const node = el('button', className, label);
    node.type = 'button';
    // The second click of a double click would answer what the first one brought.
    node.addEventListener('click', (event) => event.detail < 2 && press());

    return node;
}

const dot = (...parts: (string | null | false | undefined)[]) => parts.filter(Boolean).join(' · ');
const said = (result: ToolResult) => result.content?.find((part) => part.type === 'text')?.text;

/** One poll or event with a place of its own on the card, which a press draws again. */
class Item {
    readonly node = el('li', 'item');
    private busy = false;

    draw(...children: Child[]) {
        // The button that was pressed is replaced by the one that says what is so now, in the same place.
        const buttons = () => [...this.node.querySelectorAll('button')];
        const held = buttons().findIndex((candidate) => candidate === document.activeElement);
        this.node.replaceChildren(...el('div', '', ...children).childNodes);
        (buttons()[held] ?? (held >= 0 ? buttons()[0] : undefined))?.focus();
    }

    /** `made` answers what the tool said once it is done; a refusal is shown and the rest stays. */
    async send(name: string, args: Record<string, unknown>, failure: string): Promise<ToolResult | null> {
        if (this.busy || bridge === null) {
            return null;
        }
        this.busy = true;
        this.node.querySelector('[role=alert]')?.remove();
        this.node.setAttribute('aria-busy', 'true');
        // Not `disabled`, which would drop the focus of who presses by keyboard.
        this.node.querySelectorAll('button').forEach((candidate) => candidate.setAttribute('aria-disabled', 'true'));
        try {
            const result = await bridge.call(name, args);
            if (result.isError !== true) {
                return result;
            }
            this.refuse(said(result) ?? failure);
        } catch {
            // The client did not pass it on, or the person said no to it there.
            this.refuse(failure);
        } finally {
            this.busy = false;
            this.node.removeAttribute('aria-busy');
            this.node.querySelectorAll('button').forEach((candidate) => candidate.removeAttribute('aria-disabled'));
        }

        return null;
    }

    private refuse(why: string) {
        const alert = el('p', 'bad', why);
        alert.setAttribute('role', 'alert');
        this.node.append(alert);
    }
}

function siteLink(path: string): Child {
    const site = note?.site;

    return bridge?.canOpen === true && site !== undefined && button(t('Open on the website'), 'text', () => bridge?.open(site + path));
}

function tick(): SVGElement {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    for (const [name, value] of Object.entries({ viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '4', 'aria-hidden': 'true' })) {
        svg.setAttribute(name, value);
    }
    path.setAttribute('d', 'M20 6 9 17l-5-5');
    svg.append(path);

    return svg;
}

function drawPoll(item: Item, poll: PollAnswer) {
    const open = !poll.ended && bridge?.canCall === true && note?.votes?.includes(poll.pollId) === true;
    const vote = async (optionId: number, chosen: boolean) => {
        const result = await item.send('vote-in-poll', { poll_id: poll.pollId, option_id: optionId, chosen }, t('Could not save. Try again.'));
        const now = result?.structuredContent?.poll as PollAnswer | undefined;
        if (now !== undefined) {
            drawPoll(item, now);
            const mine = now.options.filter((option) => option.mine).map((option) => option.optionId);
            // Ids alone: the words of the choices are members' writing.
            bridge?.tell(`On the card shown to them, the person has just voted themselves in poll ${now.pollId}. Their choice now: ${mine.length === 0 ? 'none' : `option ${mine.join(', ')}`}. Nothing is left for you to call.`);
        }
    };

    item.draw(
        el('h2', '', poll.question),
        el('p', 'soft', dot(poll.place, poll.multiple ? t('Choose as many as you like') : t('Choose one'), poll.showsNames ? t('Names are shown') : t('Only the numbers are shown'))),
        el('ul', `options${poll.multiple ? ' many' : ''}`, ...poll.options.map((option) => el('li', '', choice(option, poll, open ? vote : null)))),
        el(
            'p',
            'soft foot',
            dot(
                poll.voterCount === 0 ? t('No votes yet') : poll.voterCount === 1 ? t('1 person voted') : t(':count people voted', { count: poll.voterCount }),
                poll.ended ? t('Ended') : poll.closesAt !== null && note !== null && t('Until :time', { time: formatAbsolute(poll.closesAt, { locale: language(), timeZone: note.timezone }) }),
            ),
        ),
        siteLink(`/polls/${poll.pollId}`),
    );
}

function choice(option: PollAnswer['options'][number], poll: PollAnswer, vote: ((optionId: number, chosen: boolean) => Promise<void>) | null): HTMLElement {
    const share = el('span', 'share');
    share.style.width = `${poll.voterCount === 0 ? 0 : (option.count / poll.voterCount) * 100}%`;
    const voters = option.voters ?? [];
    const names = voters.slice(0, NAMES).map((voter) => voter.name).join(language() === 'ja' ? '、' : ', ') + (voters.length > NAMES ? ` ${morePhrase(t, voters.length - NAMES)}` : '');
    const inside: Child[] = [
        share,
        (vote !== null || option.mine) && el('span', 'mark', option.mine && tick()),
        el('span', 'grow', option.label, names !== '' && el('span', 'soft names', names)),
        vote === null && option.mine && el('span', 'hidden', t('Your choice')),
        el('span', 'count', option.count === 1 ? t('1 person') : t(':count people', { count: option.count })),
    ];
    const className = `choice${option.mine ? ' mine' : ''}`;
    if (vote === null) {
        return el('div', className, ...inside);
    }
    const node = button('', className, () => void vote(option.optionId, !option.mine));
    node.append(...inside.filter((child): child is Node | string => Boolean(child)));
    node.setAttribute('aria-pressed', String(option.mine));

    return node;
}

const when = (event: EventLine) => `${formatCivilDate(event.date, { locale: language(), timeZone: 'UTC' }, true)}${event.startTime === null ? '' : ` ${event.startTime}`}`;

function drawEvent(item: Item, event: EventAnswer, waitingSlotId: number | null = null, asking = false) {
    const slots = event.slots ?? [];
    const slotsUnread = event.hasSlots === true && event.slots === undefined;
    const isWaiting = !event.participating && (event.waiting === true || (event.waitingPosition ?? null) !== null);
    const isFull = event.capacity !== null && event.participantCount >= event.capacity && slots.length === 0 && !slotsUnread;
    const refusal = event.ended ? t('This event has closed.') : event.deadlinePassed ? t('The application deadline has passed.') : null;
    const may = refusal === null && bridge?.canCall === true && note?.joins?.includes(event.eventId) === true;

    const set = async (args: Record<string, unknown>) => {
        if ((await item.send('set-event-participation', { event_id: event.eventId, ...args }, t('Could not save. Try again.'))) === null) {
            return;
        }
        const now = await openEvent(item, event.eventId);
        if (now !== null) {
            const part = now.participating ? 'taking part' : (now.waitingPosition ?? null) !== null ? 'on the waiting list' : 'not taking part';
            bridge?.tell(`On the card shown to them, the person has just answered event ${event.eventId} themselves. They are now ${part}. Nothing is left for you to call.`);
        }
    };
    const cancel = () => void set({ participating: false });
    const position = event.waitingPosition ?? null;
    const placeGoesOn = slots.length === 0 ? (event.waitingCount ?? 0) > 0 : (slots.find((slot) => slot.slotId === event.slotId)?.waitingCount ?? 0) > 0;

    item.draw(
        el('p', 'day', dot(when(event), event.dateNote)),
        el('h2', '', event.title),
        el('p', 'soft', dot(event.groupName, event.place, headcountPhrase(t, event.participantCount, event.capacity))),
        event.applicationDeadline !== null && refusal === null && el('p', 'soft', `${t('Application deadline')}: ${formatCivilDate(event.applicationDeadline, { locale: language(), timeZone: 'UTC' }, true)}`),
        event.participating && el('p', '', t('You are taking part in this event.'), slots.length > 0 && event.slotId === null && may && ` ${t('Choose a slot.')}`),
        isWaiting && refusal === null && el('p', '', position === null ? t('Waiting list') : t('You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.', { position })),
        refusal !== null && el('p', 'soft', refusal),
        refusal === null && isFull && !event.participating && !isWaiting && el('p', 'soft', t('This event is full.')),
        slots.length > 0 && drawSlots(event, slots, may, waitingSlotId, set),
        asking && el('p', 'press', `${t('Cancel your participation in this event?')} ${placeGoesOn ? t('Your place goes to the next on the waiting list.') : ''}`),
        el(
            'div',
            'press',
            asking && button(t('Cancel participation'), '', cancel),
            asking && button(t('Stay in the event'), '', () => drawEvent(item, event, waitingSlotId)),
            !asking && may && event.participating && button(t('Cancel participation'), '', () => drawEvent(item, event, waitingSlotId, true)),
            may && slotsUnread && !event.participating && button(t('Choose a slot'), 'go', () => void openEvent(item, event.eventId)),
            may && slots.length === 0 && !slotsUnread && !event.participating && !isFull && !isWaiting && button(t('Participate'), 'go', () => void set({ participating: true })),
            may && isFull && !event.participating && !isWaiting && event.waitingList && button(t('Join the waiting list'), '', () => void set({ participating: true, wait_if_full: true })),
            may && isWaiting && slots.length === 0 && button(t('Leave the waiting list'), '', cancel),
            siteLink(`/events/${event.eventId}`),
        ),
    );
}

function drawSlots(event: EventAnswer, slots: NonNullable<EventAnswer['slots']>, may: boolean, waitingSlotId: number | null, set: (args: Record<string, unknown>) => Promise<void>): HTMLElement {
    return el(
        'ul',
        'slots',
        ...slots.map((slot) => {
            const isMine = event.participating && slot.slotId === event.slotId;
            const isFull = slot.capacity !== null && slot.participantCount >= slot.capacity;
            const waitsHere = !event.participating && waitingSlotId === slot.slotId;
            const press = (label: string, args: Record<string, unknown>, className = '') => {
                const node = button(label, className, () => void set(args));
                node.setAttribute('aria-label', `${label}: ${slot.name}`);

                return node;
            };

            return el(
                'li',
                '',
                el(
                    'div',
                    'grow',
                    el('p', '', slot.name),
                    el('p', 'soft', dot(headcountPhrase(t, slot.participantCount, slot.capacity), slot.waitingCount > 0 && `${t('Waiting list')} ${slot.waitingCount}`)),
                    isMine && el('p', '', t('You are taking part in this slot.')),
                ),
                may && !isMine && !isFull && (event.participating ? press(t('Change to this slot'), { participating: true, slot_id: slot.slotId }) : press(t('Participate'), { participating: true, slot_id: slot.slotId }, 'go')),
                may && isFull && waitsHere && press(t('Leave the waiting list'), { participating: false }),
                may && isFull && !waitsHere && !event.participating && event.waitingList && press(t('Join the waiting list'), { participating: true, wait_if_full: true, slot_id: slot.slotId }),
                !isMine && isFull && !waitsHere && (!may || event.participating || !event.waitingList) && el('span', 'soft', t('Full')),
            );
        }),
    );
}

/** The event as it stands now, with its slots, where a list had only a line of it. */
async function openEvent(item: Item, eventId: number): Promise<EventAnswer | null> {
    const result = await item.send('read-event', { event_id: eventId }, t('Could not load. Try again.'));
    const event = result?.structuredContent?.event as EventAnswer | undefined;
    if (result === null || event === undefined) {
        return null;
    }
    const about = result._meta?.[NOTE] as Note | undefined;
    if (note !== null && about?.joins !== undefined) {
        note.joins = [...new Set([...(note.joins ?? []).filter((id) => id !== eventId), ...about.joins])];
    }
    drawEvent(item, event, about?.waitingSlotId ?? null);

    return event;
}

function calendarRows(entries: CalendarEntry[], events: EventLine[]): Item[] {
    const rows = [
        ...entries.flatMap((entry) => entry.days.map((day) => ({ day, time: entry.startTime, entry, event: null }))),
        ...events.map((event) => ({ day: event.date, time: event.startTime, entry: null, event })),
    ].sort((a, b) => `${a.day} ${a.time ?? ''}`.localeCompare(`${b.day} ${b.time ?? ''}`));

    return rows.map(({ day, entry, event }) => {
        const item = new Item();
        if (event !== null) {
            item.draw(
                el('p', 'day', when(event)),
                el('h2', '', event.title),
                event.place !== null && el('p', 'soft', event.place),
                event.participating ? el('p', '', t('You are taking part in this event.')) : event.waiting === true && el('p', '', t('Waiting list')),
                bridge?.canCall === true && el('div', 'press', button(t('Details'), '', () => void openEvent(item, event.eventId))),
            );
        } else {
            const time = entry.startTime === null ? '' : ` ${entry.startTime}${entry.endTime === null ? '' : `–${entry.endTime}`}`;
            item.draw(el('p', 'day', `${formatCivilDate(day, { locale: language(), timeZone: 'UTC' }, true)}${time}`), el('p', '', entry.title), entry.place !== null && el('p', 'soft', entry.place));
        }

        return item;
    });
}

function list(items: Item[], empty: string) {
    if (items.length === 0) {
        root.replaceChildren(el('p', 'soft', empty));

        return;
    }
    const rows = el('ul', '', ...items.slice(0, ROWS).map((item) => item.node));
    const more = items.length > ROWS && button(morePhrase(t, items.length - ROWS), 'text', () => {
        rows.append(...items.slice(ROWS).map((item) => item.node));
        rows.children[ROWS]?.querySelector('button')?.focus();
        root.lastElementChild?.remove();
    });
    root.replaceChildren(rows, ...(more === false ? [] : [more]));
}

function one<T>(data: T, draw: (item: Item, data: T) => void): Item {
    const item = new Item();
    draw(item, data);

    return item;
}

/** The same question again, for an answer that has lain in a conversation. */
function askAgain(data: Record<string, unknown>): Promise<ToolResult> | null {
    if (note === null || bridge?.canCall !== true || Math.abs(Date.now() - Date.parse(note.at)) < STALE_MS) {
        return null;
    }
    const name = 'poll' in data ? 'read-poll' : 'polls' in data ? 'list-polls' : 'event' in data ? 'read-event' : 'entries' in data ? 'list-calendar-entries' : 'list-events';

    return bridge.call(name, input);
}

function draw(result: ToolResult) {
    const data = result.structuredContent;
    // The AI says in words what went wrong.
    if (data === undefined || result.isError === true) {
        root.replaceChildren();

        return;
    }
    note = (result._meta?.[NOTE] as Note | undefined) ?? null;
    document.documentElement.lang = language();

    if ('poll' in data) {
        list([one(data.poll as PollAnswer, drawPoll)], '');
    } else if ('polls' in data) {
        list((data.polls as PollAnswer[]).map((poll) => one(poll, drawPoll)), t('No votes yet'));
    } else if ('event' in data) {
        list([one(data.event as EventAnswer, (item, event) => drawEvent(item, event, note?.waitingSlotId ?? null))], '');
    } else if ('entries' in data) {
        list(calendarRows(data.entries as CalendarEntry[], data.events as EventLine[]), t('Nothing planned'));
    } else if ('events' in data) {
        list((data.events as EventAnswer[]).map((event) => one(event, drawEvent)), t('No events to show.'));
    }
}

async function show(result: ToolResult) {
    await ready;
    draw(result);
    const again = askAgain(result.structuredContent ?? {});
    if (again === null) {
        return;
    }
    // What was so then stays to be read, and cannot be pressed.
    root.inert = true;
    root.prepend(el('p', 'soft', t('Loading…')));
    try {
        draw(await again);
    } catch {
        draw({ ...result, _meta: {} });
    } finally {
        root.inert = false;
    }
}

function dress(context: HostContext) {
    if (context.theme !== undefined) {
        document.documentElement.dataset.theme = context.theme;
    }
    for (const [name, value] of Object.entries(context.styles?.variables ?? {})) {
        if (name.startsWith('--') && value !== undefined) {
            document.documentElement.style.setProperty(name, value);
        }
    }
    if (context.locale !== undefined) {
        const primary = context.locale.split('-')[0]!;
        hostLocale = primary in texts ? primary : 'en';
    }
}

const ready = connect({ onResult: (result) => void show(result), onInput: (args) => (input = args), onContext: dress }).then((made) => (bridge = made));
