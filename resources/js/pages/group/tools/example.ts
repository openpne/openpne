import type { ToolRecord } from './store';
import type { Person } from './tool-frame';

const pad = (value: number) => String(value).padStart(2, '0');
const text = (day: Date) => `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;

/** What a shipped mini app is tried with. In its JSON "{1}" is a person, "{id1}" their id, "{day-3}" a day counted from today and "{monday}" this week's. */
export function exampleRecords(records: unknown[], people: Person[], today: Date): ToolRecord[] {
    const day = (from: number) => text(new Date(today.getFullYear(), today.getMonth(), today.getDate() + from, 12));
    const fill = (value: unknown): unknown => {
        if (Array.isArray(value)) {
            return value.map(fill);
        }
        if (typeof value === 'object' && value !== null) {
            return Object.fromEntries(Object.entries(value).map(([key, one]) => [key, fill(one)]));
        }
        const [, kind, number] = (typeof value === 'string' && /^\{(id|day|monday)?([+-]?\d+)?\}$/.exec(value)) || [];
        if (kind === undefined && number === undefined) {
            return value;
        }

        return kind === 'monday' ? day(-((today.getDay() + 6) % 7)) : kind === 'day' ? day(Number(number)) : kind === 'id' ? people[Number(number)]!.id : people[Number(number)];
    };

    // "thrown" is how the dice of a record fell, which the site keeps beside its data.
    return records.map((one, i) => {
        const { thrown = null, ...data } = one as Record<string, unknown>;

        return { id: i + 1, data: JSON.stringify(fill(data)), by: people[1 + (i % (people.length - 1))]!, at: today.toISOString(), version: 1, roll: thrown as ToolRecord['roll'] };
    });
}
