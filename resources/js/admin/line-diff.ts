export interface DiffLine {
    side: 'same' | 'gone' | 'new';
    /** The line in up to three parts; the middle one is what differs from the line it took the place of. */
    parts: [string, string, string];
}

/** Cells of the table beyond which the changed stretch is given as a whole, one text for the other. */
const MOST = 1_000_000;

/** What changed between two texts, line by line. */
export function lineDiff(before: string, after: string): DiffLine[] {
    const from = before === '' ? [] : before.split('\n');
    const to = after === '' ? [] : after.split('\n');
    let head = 0;
    while (head < from.length && head < to.length && from[head] === to[head]) head++;
    let tail = 0;
    while (tail < from.length - head && tail < to.length - head && from[from.length - 1 - tail] === to[to.length - 1 - tail]) tail++;

    const same = (text: string): DiffLine => ({ side: 'same', parts: [text, '', ''] });

    return [
        ...from.slice(0, head).map(same),
        ...middle(from.slice(head, from.length - tail), to.slice(head, to.length - tail)),
        ...from.slice(from.length - tail).map(same),
    ];
}

function middle(from: string[], to: string[]): DiffLine[] {
    if (from.length * to.length > MOST) {
        return replaced(from, to);
    }
    // common(i, j): the most lines from.slice(i) and to.slice(j) share in order.
    const width = to.length + 1;
    const table = new Uint32Array((from.length + 1) * width);
    const common = (i: number, j: number) => table[i * width + j] ?? 0;
    for (let i = from.length - 1; i >= 0; i--) {
        for (let j = to.length - 1; j >= 0; j--) {
            table[i * width + j] = from[i] === to[j] ? common(i + 1, j + 1) + 1 : Math.max(common(i + 1, j), common(i, j + 1));
        }
    }

    const lines: DiffLine[] = [];
    let gone: string[] = [];
    let added: string[] = [];
    let i = 0;
    let j = 0;
    while (i < from.length || j < to.length) {
        const left = from[i];
        const right = to[j];
        if (left !== undefined && left === right) {
            lines.push(...replaced(gone, added), { side: 'same', parts: [left, '', ''] });
            gone = [];
            added = [];
            i++;
            j++;
        } else if (left !== undefined && (right === undefined || common(i + 1, j) >= common(i, j + 1))) {
            gone.push(left);
            i++;
        } else if (right !== undefined) {
            added.push(right);
            j++;
        }
    }

    return [...lines, ...replaced(gone, added)];
}

/** Lines that took the place of others. As many of each are read as pairs, with the part that differs marked. */
function replaced(gone: string[], added: string[]): DiffLine[] {
    const pairs = gone.length === added.length ? gone.map((line, index) => differing([...line], [...(added[index] ?? '')])) : [];
    const whole = (text: string): DiffLine['parts'] => ['', text, ''];

    return [
        ...gone.map((line, index): DiffLine => ({ side: 'gone', parts: pairs[index]?.[0] ?? whole(line) })),
        ...added.map((line, index): DiffLine => ({ side: 'new', parts: pairs[index]?.[1] ?? whole(line) })),
    ];
}

function differing(from: string[], to: string[]): [DiffLine['parts'], DiffLine['parts']] {
    let head = 0;
    while (head < from.length && head < to.length && from[head] === to[head]) head++;
    let tail = 0;
    while (tail < from.length - head && tail < to.length - head && from[from.length - 1 - tail] === to[to.length - 1 - tail]) tail++;
    const cut = (text: string[]): DiffLine['parts'] => [
        text.slice(0, head).join(''),
        text.slice(head, text.length - tail).join(''),
        text.slice(text.length - tail).join(''),
    ];

    return [cut(from), cut(to)];
}
