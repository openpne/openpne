import type { PollData, PollDraft } from './types.ts';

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
