import { Link } from '@inertiajs/react';
import { createContext, type ReactNode, use, useMemo, useRef } from 'react';
import { ActionSheet } from '@/components/row/action-sheet';
import { Timestamp } from '@/components/timestamp';
import { Heading } from '@/components/ui/heading';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { type GroupWord, splitWords } from '@/lib/group-words';
import { useT } from '@/lib/i18n';
import { useCoarsePointer } from '@/lib/use-coarse-pointer';

export type OpenWord = (word: GroupWord, at: DOMRect, opener: HTMLElement | null) => void;

/** Held apart from the rows, which are memoized: `marked` says which words a message marks. */
export const WordMarks = createContext<{ marked: (messageId: number) => readonly GroupWord[]; open: OpenWord } | null>(null);

const NONE: readonly GroupWord[] = [];

/** What draws the plain text of a message; undefined where nothing in it is marked. */
export function useWordMarks(messageId: number): ((text: string) => ReactNode) | undefined {
    const marks = use(WordMarks);
    const words = marks?.marked(messageId) ?? NONE;

    return useMemo(
        () => (marks === null || words.length === 0 ? undefined : (text) => <MarkedText text={text} words={words} open={marks.open} />),
        [marks, words],
    );
}

function MarkedText({ text, words, open }: { text: string; words: readonly GroupWord[]; open: OpenWord }) {
    return splitWords(text, words).map(({ word, text: said }, i) =>
        word === null ? (
            said
        ) : (
            // Not a <button>, whose text a selection leaves out and a line cannot break in.
            <span
                key={i}
                role="button"
                tabIndex={0}
                aria-haspopup="dialog"
                data-word
                className="cursor-pointer rounded-sm underline decoration-muted-foreground decoration-dotted decoration-2 underline-offset-4 outline-none hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring"
                onClick={(event) => open(word, event.currentTarget.getClientRects()[0] ?? event.currentTarget.getBoundingClientRect(), event.currentTarget)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        open(word, event.currentTarget.getBoundingClientRect(), event.currentTarget);
                    }
                }}
            >
                {said}
            </span>
        ),
    );
}

export interface ShownWord {
    word: GroupWord;
    at: DOMRect;
    opener: HTMLElement | null;
}

/** What a word means and where it was said first: beside the word for a cursor, on the foot of the screen for a finger. */
export function WordCard({ shown, groupId, onClose }: { shown: ShownWord | null; groupId: number; onClose: () => void }) {
    const t = useT();
    const coarse = useCoarsePointer();
    const at = shown?.at;
    const anchor = useMemo(() => ({ current: { getBoundingClientRect: () => at ?? new DOMRect() } }), [at]);
    const opener = useRef<HTMLElement | null>(null);
    opener.current = shown?.opener ?? opener.current;

    if (coarse) {
        return (
            <ActionSheet open={shown !== null} onOpenChange={(open) => !open && onClose()} title={shown?.word.word ?? ''} scrim="light" returnFocusTo={opener}>
                {shown !== null && <WordBody word={shown.word} groupId={groupId} />}
            </ActionSheet>
        );
    }

    return (
        <Popover open={shown !== null} onOpenChange={(open) => !open && onClose()}>
            <PopoverAnchor virtualRef={anchor} />
            <PopoverContent
                aria-label={shown === null ? t('Word') : shown.word.word}
                align="start"
                className="w-80"
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    opener.current?.focus({ preventScroll: true });
                }}
            >
                {shown !== null && (
                    <div className="p-2">
                        <WordBody word={shown.word} groupId={groupId} />
                    </div>
                )}
            </PopoverContent>
        </Popover>
    );
}

function WordBody({ word, groupId }: { word: GroupWord; groupId: number }) {
    return (
        <div className="space-y-3">
            <div className="space-y-1">
                <Heading as="h2" variant="section" className="wrap-anywhere">
                    {word.word}
                </Heading>
                <p className="text-sm wrap-anywhere">{word.meaning}</p>
            </div>
            <FirstSaidLine word={word} groupId={groupId} />
        </div>
    );
}

/** The message a word was first said in, as a way there. */
export function FirstSaidLine({ word, groupId }: { word: GroupWord; groupId: number }) {
    const t = useT();
    const first = word.first;
    if (first === null) {
        return null;
    }

    return (
        <Link href={`/groups/${groupId}/talk?m=${first.id}`} className="group/first flex items-start gap-3 rounded text-sm text-muted-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <span className="min-w-0 flex-1">
                <span className="line-clamp-2 wrap-anywhere text-link group-hover/first:underline">{first.excerpt}</span>
                <span className="mt-0.5 block text-xs">
                    {first.author?.name ?? t('%Withdrawn_member%')} <Timestamp at={first.at} preset="absolute" />
                </span>
            </span>
            {first.picture !== null && <img src={first.picture.thumbnailUrl} alt="" className="size-14 shrink-0 rounded-field object-cover" />}
        </Link>
    );
}
