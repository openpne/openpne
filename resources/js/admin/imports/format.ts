import { baseName, type Entry } from './archive.ts';
import type { Kind, Post, Problem, Reading, SourceFile, SourceGroup } from './types.ts';

/** docs/importing-from-another-service.md says all of this to the one who writes the file. */
export const FORMAT_VERSION = 1;
/** App\Features\Import\ImportedPost::MAX_BODY */
const MAX_TEXT = 16_000;
/** App\Admin\Http\ImportsController::MAX_FILES */
const MAX_FILES = 200;
/** The longest name a group form takes. */
export const GROUP_NAME = 64;

type Type = 'group' | 'person' | Kind;
type Line = Record<string, unknown> & { type: Type; id: string };

const FIELDS: Record<Type | 'import', { required: string[]; optional: string[] }> = {
    import: { required: ['type', 'version', 'source'], optional: [] },
    group: { required: ['type', 'id', 'name'], optional: [] },
    person: { required: ['type', 'id', 'name'], optional: [] },
    message: { required: ['type', 'id', 'group', 'person', 'at'], optional: ['text', 'reply_to', 'files'] },
    topic: { required: ['type', 'id', 'group', 'person', 'at', 'title'], optional: ['text', 'files'] },
    comment: { required: ['type', 'id', 'topic', 'person', 'at'], optional: ['text', 'files'] },
};
const LENGTHS: Record<string, number> = { source: 64, id: 500, title: 255, text: MAX_TEXT };

const quoted = (value: unknown): string => {
    const text = JSON.stringify(value) ?? 'undefined';

    return text.length > 80 ? `${text.slice(0, 80)}…` : text;
};

export type Checked = { reading: Reading; problems: [] } | { reading: null; problems: Problem[] };

/** Reads the one `.jsonl` among what was picked, and says everything that is wrong with it rather than the first thing. */
export async function readImport(entries: Entry[], now = Date.now()): Promise<Checked> {
    const refused = (text: string): Checked => ({ reading: null, problems: [{ line: null, text }] });
    const [data, ...more] = entries.filter(({ path }) => /\.jsonl$/i.test(path));
    if (data === undefined) {
        return refused('There is no .jsonl file. The data has to be in a file named openpne-import.jsonl.');
    }
    if (more.length > 0) {
        return refused(`There is more than one .jsonl file: ${[data, ...more].map(({ path }) => path).join(', ')}. Put everything in one.`);
    }
    let text: string;
    try {
        text = new TextDecoder('utf-8', { fatal: true }).decode(await (await data.read()).arrayBuffer());
    } catch (error) {
        if (error instanceof TypeError) {
            return refused(`${data.path} is not in UTF-8.`);
        }
        throw error;
    }
    const folder = data.path.slice(0, data.path.length - baseName(data.path).length);
    const beside = new Map(entries.filter((entry) => entry !== data && entry.path.startsWith(folder)).map((entry) => [entry.path.slice(folder.length).normalize('NFC'), entry]));

    return check(text, beside, now);
}

/** @param beside  the files that came with it, by their path from it */
export function check(text: string, beside: Map<string, Entry>, now = Date.now()): Checked {
    const problems: Problem[] = [];
    const found: Record<Type, Map<string, { n: number; line: Line }>> = { group: new Map(), person: new Map(), message: new Map(), topic: new Map(), comment: new Map() };
    let source: string | undefined;
    let begun = false;

    for (const [index, raw] of text.replace(/^\uFEFF/, '').split(/\r?\n/).entries()) {
        const n = index + 1;
        const say = (text: string) => problems.push({ line: n, text });
        if (raw.trim() === '') {
            continue;
        }
        let line: unknown;
        try {
            line = JSON.parse(raw);
        } catch {
            line = undefined;
        }
        if (typeof line !== 'object' || line === null || Array.isArray(line)) {
            say('This line is not a JSON object. Each line has to hold one whole object.');
            begun = true;
            continue;
        }
        const type = (line as { type?: unknown }).type;
        if (!begun) {
            begun = true;
            if (type !== 'import') {
                say(`The first line has to be {"type":"import","version":${FORMAT_VERSION},"source":"<name of the service>"}.`);
            }
        } else if (type === 'import') {
            say('Only the first line can be of type "import".');
            continue;
        }
        if (typeof type !== 'string' || !Object.hasOwn(FIELDS, type)) {
            say(`"type" is ${quoted(type)}, and has to be one of: ${Object.keys(FIELDS).join(', ')}.`);
            continue;
        }
        fields(type as Type | 'import', line as Record<string, unknown>, say, now);
        if (type === 'import') {
            source = (line as { source?: string }).source;
            continue;
        }
        const { id } = line as Line;
        if (typeof id !== 'string') {
            continue;
        }
        const same = found[type as Type].get(id);
        if (same) {
            say(`"id" ${quoted(id)} is used by the ${type} on line ${same.n} already. Each ${type} of the file needs an id of its own.`);
        } else {
            // Kept with its faults, so that those who name it are not faulted for it.
            found[type as Type].set(id, { n, line: line as Line });
        }
    }
    if (!begun) {
        problems.push({ line: null, text: 'The file is empty.' });
    }

    const named = new Set<string>();
    const zoned = { with: 0, without: 0 };
    for (const kind of ['message', 'topic', 'comment'] as const) {
        for (const { n, line } of found[kind].values()) {
            const say = (text: string) => problems.push({ line: n, text });
            const points = (field: string, at: Type) => {
                const id = line[field];
                if (typeof id === 'string' && !found[at].has(id)) {
                    say(`"${field}" is ${quoted(id)}, and no line of type "${at}" has that id.`);
                }
            };
            points('person', 'person');
            points(kind === 'comment' ? 'topic' : 'group', kind === 'comment' ? 'topic' : 'group');
            points('reply_to', 'message');
            if (typeof line.at === 'string') {
                zoned[hasOffset(line.at) ? 'with' : 'without'] ||= n;
            }
            for (const path of Array.isArray(line.files) ? line.files : []) {
                if (typeof path === 'string') {
                    named.add(plain(path));
                    if (!beside.has(plain(path))) {
                        say(`"files" names ${quoted(path)}, which is not among the files. Paths are taken from the folder the .jsonl file is in.`);
                    }
                }
            }
        }
    }
    if (zoned.with > 0 && zoned.without > 0) {
        problems.push({ line: zoned.without, text: `"at" has no offset from UTC here, and has one on line ${zoned.with}. Give it on every line, or on none.` });
    }

    const reading = problems.length > 0 ? null : gather(source!, found, beside, problems);
    if (reading === null || problems.length > 0) {
        return { reading: null, problems: problems.sort((a, b) => (a.line ?? 0) - (b.line ?? 0)) };
    }

    return { reading: { ...reading, unnamed: [...beside.keys()].filter((path) => !named.has(path)) }, problems: [] };
}

const plain = (path: string): string => path.replace(/^(\.\/)+/, '').normalize('NFC');
const hasOffset = (at: string): boolean => /(?:Z|[+-]\d{2}:\d{2})$/.test(at);
const instant = (at: string): number => Date.parse(hasOffset(at) ? at : `${at}Z`);

/** What can be told from the line alone. */
function fields(type: Type | 'import', line: Record<string, unknown>, say: (text: string) => void, now: number): void {
    const { required, optional } = FIELDS[type];
    for (const field of required) {
        if (line[field] === undefined) {
            say(`"${field}" is missing.`);
        }
    }
    for (const [field, value] of Object.entries(line)) {
        if (!required.includes(field) && !optional.includes(field)) {
            say(`"${field}" is not a field of "${type}", which has: ${[...required, ...optional].join(', ')}.`);
        } else if (field === 'version') {
            if (value !== FORMAT_VERSION) {
                say(`"version" is ${quoted(value)}, and has to be the number ${FORMAT_VERSION}, the version this site reads.`);
            }
        } else if (field === 'files') {
            if (!Array.isArray(value) || !value.every((path) => typeof path === 'string')) {
                say('"files" has to be a list of paths.');
            } else if (value.length > MAX_FILES) {
                say(`"files" has ${value.length} paths, and one ${type} can have ${MAX_FILES}.`);
            }
        } else if (typeof value !== 'string') {
            say(`"${field}" is ${quoted(value)}, and has to be a string.${value === null && optional.includes(field) ? ' Leave the field out where there is nothing.' : ''}`);
        } else {
            written(type, field, value, say, now);
        }
    }
    if ((type === 'message' || type === 'comment') && !(Array.isArray(line.files) && line.files.length > 0) && (line.text === undefined || (typeof line.text === 'string' && line.text.trim() === ''))) {
        say(`This ${type} has neither "text" nor "files".`);
    }
}

function written(type: Type | 'import', field: string, value: string, say: (text: string) => void, now: number): void {
    const most = field === 'name' ? (type === 'group' ? GROUP_NAME : 255) : LENGTHS[field];
    if (most !== undefined && value.length > most && [...value].length > most) {
        say(`"${field}" has ${[...value].length} characters, and can have ${most}.`);
    }
    if (/\p{Surrogate}/u.test(value)) {
        say(`"${field}" holds half of a character (an unpaired surrogate).`);
    }
    if (field === 'at') {
        time(value, say, now);
    } else if (field !== 'text' && field !== 'type') {
        if (value.trim() === '') {
            say(`"${field}" is empty.`);
        } else if (value !== value.trim()) {
            say(`"${field}" ${quoted(value)} begins or ends with a space.`);
        } else if (/[\r\n]/.test(value) && (field === 'title' || field === 'name' || field === 'source')) {
            say(`"${field}" has to be a single line.`);
        }
    }
}

function time(at: string, say: (text: string) => void, now: number): void {
    const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?$/.exec(at);
    const parsed = match ? Date.parse(`${match[1]}T${match[2]}${match[3] ?? ':00'}Z`) : NaN;
    // The 30th of February is read as a day of March by some.
    if (Number.isNaN(parsed) || new Date(parsed).toISOString().slice(0, 16) !== at.slice(0, 16)) {
        say(`"at" is ${quoted(at)}, and has to be a time such as "2026-04-04T09:05:00+09:00", or "2026-04-04T09:05:00" where the time zone is not known.`);
    } else if (parsed < Date.parse('1990-01-02T00:00:00Z') || parsed > now + 24 * 3600_000) {
        say(`"at" is ${quoted(at)}, which is ${parsed < now ? 'before 1990' : 'in the future'}.`);
    }
}

type Found = Record<Type, Map<string, { n: number; line: Line }>>;

function gather(source: string, found: Found, beside: Map<string, Entry>, problems: Problem[]): Omit<Reading, 'unnamed'> {
    const groups = new Map<string, SourceGroup>([...found.group].map(([id, { line }]) => [id, { id, name: String(line.name), posts: [] }]));
    for (const kind of ['topic', 'comment', 'message'] as const) {
        const rows = [...found[kind].values()].sort((a, b) => instant(String(a.line.at)) - instant(String(b.line.at)) || a.n - b.n);
        const place = new Map(rows.map(({ line }, at) => [line.id, at]));
        for (const [at, { n, line }] of rows.entries()) {
            const group = kind === 'comment' ? found.topic.get(String(line.topic))!.line.group : line.group;
            if (typeof line.reply_to === 'string') {
                if (found.message.get(line.reply_to)!.line.group !== group) {
                    problems.push({ line: n, text: `"reply_to" is ${quoted(line.reply_to)}, a message of another group.` });
                } else if (place.get(line.reply_to)! >= at) {
                    problems.push({ line: n, text: `"reply_to" is ${quoted(line.reply_to)}, a message that was not written before this one.` });
                }
            }
            groups.get(String(group))!.posts.push(post(kind, line, found, beside));
        }
    }

    return { source, groups: [...groups.values()].filter(({ posts }) => posts.length > 0) };
}

function post(kind: Kind, line: Line, found: Found, beside: Map<string, Entry>): Post {
    const person = found.person.get(String(line.person))!.line;

    return {
        kind,
        id: line.id,
        at: String(line.at),
        person: { id: person.id, name: String(person.name) },
        ...(kind === 'topic' && { title: String(line.title) }),
        text: typeof line.text === 'string' ? line.text : '',
        ...(typeof line.reply_to === 'string' && { replyTo: line.reply_to }),
        ...(kind === 'comment' && { topic: String(line.topic) }),
        files: ((line.files ?? []) as string[]).map((path): SourceFile => {
            const { size, read } = beside.get(plain(path))!;

            return { name: baseName(path), size, read };
        }),
    };
}

/** One mistake of a program is on every line it wrote: what is said of each kind of fault. */
const EACH = 3;

/** The same fault on another line says the same but for the value and the numbers. */
const fault = (text: string): string => text.replace(/^("\w+" |"\w+" is |"\w+" names )(?:"(?:[^"\\]|\\.)*"?…?|\S+)/, '$1').replace(/\d+/g, '#');

/** The list as it is handed back to the one who made the file. */
export function problemsText(problems: Problem[], most = 100): string {
    const alike = new Map<string, Problem[]>();
    for (const problem of problems) {
        const key = fault(problem.text);
        const same = alike.get(key);
        if (same) {
            same.push(problem);
        } else {
            alike.set(key, [problem]);
        }
    }
    const lines = [...alike.values()].flatMap((same) => [
        ...same.slice(0, EACH).map(({ line, text }) => (line === null ? `- ${text}` : `- line ${line}: ${text}`)),
        ...(same.length > EACH ? [`- … and ${same.length - EACH} more like the last, to line ${same.at(-1)!.line}`] : []),
    ]);

    return [
        `OpenPNE could not import the file. ${problems.length === 1 ? 'There is 1 problem' : `There are ${problems.length} problems`}:`,
        ...lines.slice(0, most),
        ...(lines.length > most ? ['- … and other kinds of problems. Correct these first.'] : []),
    ].join('\n');
}
