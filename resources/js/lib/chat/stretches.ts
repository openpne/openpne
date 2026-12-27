import type { ChatStreamRow } from './types';

/** How many messages a stretch is made with: about a phone's screen or two, so that few beyond what is seen stay drawn. */
export const STRETCH = 20;

export interface Stretch<M> {
    key: string;
    messages: readonly M[];
    /** The message above its first. */
    before: M | undefined;
}

const same = <M>(a: Stretch<M>, b: Stretch<M>): boolean =>
    a.before === b.before && a.messages.length === b.messages.length && a.messages.every((message, at) => message === b.messages[at]);

/**
 * A long conversation cut into parts that are drawn by themselves, so that a change to one message leaves the others alone.
 *
 * A message stays in the part it was first put in, whatever is loaded above or said below. What arrives between or
 * after messages already here joins the part above it, the last part only until it is full. A part in which nothing changed is the very one of `last`.
 */
export function stretchesOf<M extends ChatStreamRow>(messages: readonly M[], last: readonly Stretch<M>[] = []): Stretch<M>[] {
    const partOf = new Map(last.flatMap((stretch) => stretch.messages.map((message) => [message.id, stretch.key] as const)));
    const held = new Map(last.map((stretch) => [stretch.key, stretch]));
    const taken = new Set<string>();
    const stretches: Stretch<M>[] = [];

    const add = (start: number, end: number, key = String(messages[start]!.id)) => {
        while (taken.has(key)) {
            key += '+';
        }
        taken.add(key);
        const stretch = { key, messages: messages.slice(start, end), before: messages[start - 1] };
        const kept = held.get(key);
        stretches.push(kept !== undefined && same(kept, stretch) ? kept : stretch);
    };
    const known = (at: number) => partOf.get(messages[at]!.id);

    let start = 0;
    while (start < messages.length) {
        const key = known(start);
        let end = start + 1;
        if (key !== undefined) {
            while (end < messages.length && (known(end) ?? key) === key) {
                end += 1;
            }
            if (end === messages.length) {
                // The new ones at the foot, beyond what fills this part.
                let foot = end;
                while (known(foot - 1) === undefined) {
                    foot -= 1;
                }
                end = Math.min(end, Math.max(foot, start + STRETCH));
            }
            add(start, end, key);
        } else {
            while (end < messages.length && known(end) === undefined) {
                end += 1;
            }
            // Counted from the end, so that the short one is the furthest back.
            for (let cut = start + ((end - start) % STRETCH || STRETCH); start < end; cut += STRETCH) {
                add(start, cut);
                start = cut;
            }
        }
        start = end;
    }

    return stretches;
}
