import type { ComposeFormat } from '@/components/compose/editor-mode';
import type { KeptMessage } from './kept';

const URLS = /((?:https?|ftp):\/\/[^\s<>*`[\]\u0080-\uffff]+)/gi;

/** A line that would open a list, a heading or a rule, or make the line above it a heading. */
const BLOCK_START = /^(?:[-+](?=[ \t]|$)|#{1,6}(?=[ \t]|$)|\d{1,9}(?=[.)](?:[ \t]|$))|-+[ \t]*$|=+[ \t]*$|\||:?-+:?[ \t]*\|)/;

/** Writes what was said as Markdown that shows the same words (docs/internals/body-text.md). A URL stays bare, for the server to link. */
export function asMarkdown(text: string): string {
    return text
        .split('\n')
        .map((line) =>
            line
                .replace(/^[ \t]+/, '')
                .split(URLS)
                .map((part, at) => (at % 2 === 1 ? part : part.replace(/&(?=#?\w+;)/g, '&amp;').replace(/[\\`*_~[\]]/g, '\\$&').replace(/</g, '&lt;').replace(/>/g, '&gt;')))
                .join('')
                .replace(BLOCK_START, (start) => (/^\d/.test(start) ? `${start}\\` : `\\${start}`)),
        )
        .join('\n');
}

/**
 * The words in the order they were said. A day is named where it is not today, as "tomorrow" says nothing without it, and a speaker
 * where `named`, once for a run of messages. Those who have withdrawn share a name, so each of their messages has it.
 */
export function bodyOf(
    messages: KeptMessage[],
    { format, named, dayOf, today, dayName, speakerName }: {
        format: ComposeFormat;
        named: boolean;
        dayOf: (iso: string) => string | null;
        today: string | null;
        dayName: (day: string) => string;
        speakerName: (author: KeptMessage['author']) => string;
    },
): string {
    const markdown = format === 'markdown';
    const blocks: string[] = [];
    let day: string | null = today;
    let speaker: number | null | undefined;

    for (const message of messages) {
        const on = dayOf(message.createdAt);
        if (on !== day && on !== null) {
            day = on;
            speaker = undefined;
            blocks.push(dayName(on));
        }
        const text = markdown ? asMarkdown(message.body) : message.body;
        const who = message.author?.id ?? null;
        if (named && (who === null || who !== speaker)) {
            const name = speakerName(message.author);
            blocks.push(`${markdown ? `**${asMarkdown(name)}**` : name}\n${text}`);
        } else if (named) {
            blocks[blocks.length - 1] += `\n${text}`;
        } else {
            blocks.push(text);
        }
        speaker = who;
    }

    return blocks.join('\n\n');
}
