import { POLL_LIMITS, type PollData, type PollDraft } from './types.ts';

export interface Vote {
    option: number;
    chosen: boolean;
}

/** The poll as it will read once the server has taken these, drawn meanwhile. The faces wait for the answer. */
export function withVotes(poll: PollData, votes: Vote[]): PollData {
    return votes.reduce((now, { option, chosen }) => {
        const had = now.options.some((choice) => choice.mine);
        const options = now.options.map((choice) => {
            const mine = choice.id === option ? chosen : choice.mine && (now.multiple || !chosen);

            return mine === choice.mine ? choice : { ...choice, mine, count: choice.count + (mine ? 1 : -1) };
        });
        const has = options.some((choice) => choice.mine);

        return { ...now, options, voters: now.voters + Number(has) - Number(had) };
    }, poll);
}

/** An answer drawn where this copy stands, which it does not know. */
export function inPlaceOf(copy: PollData, answer: PollData): PollData {
    return { ...answer, isAsked: copy.isAsked, source: copy.source };
}

export function usableOptions(options: string[]): string[] {
    return [...new Set(options.map((option) => option.trim()).filter((option) => option !== ''))];
}

/** The choices in a text that has one a line. */
export function choiceLines(text: string): string[] {
    return text
        .split(/[\r\n]+/)
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

/** Several lines pasted into one of the choices: the empty ones after it are filled before any is added. */
export function pasteLines(options: string[], at: number, lines: string[]): string[] {
    let spare = lines.length - 1;

    return [...options.slice(0, at), ...lines, ...options.slice(at + 1).filter((option) => option.trim() !== '' || spare-- <= 0)];
}

/** Counted as the server does, in characters and not in UTF-16 units. */
export function isLongChoice(option: string): boolean {
    return [...option].length > POLL_LIMITS.label;
}

/** The first of the messages a refused poll came back with, which are keyed by its parts. */
export function pollErrorIn(errors: Partial<Record<string, string>>): string | null {
    return Object.entries(errors).find(([key, message]) => message && (key === 'poll' || key.startsWith('poll.')))?.[1] ?? null;
}

export function appendPoll(form: FormData, poll: PollDraft): void {
    form.append('poll[question]', poll.question);
    poll.options.forEach((option) => form.append('poll[options][]', option));
    form.append('poll[multiple]', poll.multiple ? '1' : '0');
    form.append('poll[names]', poll.names ? '1' : '0');
    if (poll.closes_at !== null) {
        form.append('poll[closes_at]', poll.closes_at);
    }
}
