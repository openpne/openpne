import { SmilePlus } from 'lucide-react';
import { type RefObject, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Tip, Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { ReactionFace, faceOf } from '@/components/reactions/reaction-face';
import { intendEffect, playIntended } from '@/lib/reactions/effects';
import type { ReactionChip, ReactionOption, ReactorGroup } from '@/lib/reactions/types';
import { useT } from '@/lib/i18n';
import { focused, returnFocus } from '@/lib/return-focus';
import { useLongPress } from '@/lib/use-long-press';
import { cn } from '@/lib/utils';

/**
 * A tap on a chip is that emoji's own toggle, drawn from the chip's `mine`, so what the control does
 * is what the row already shows.
 */
const CHIP_BASE =
    'inline-flex min-h-8 items-center gap-1 rounded-full border px-2 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';

const CHIP_MINE = 'border-selected bg-tint/10 text-foreground';

const CHIP_THEIRS = 'border-input text-muted-foreground';

export interface RowReactions {
    chips: ReactionChip[];
    vocabulary: ReactionOption[];
    /** Both absent for a reader who may not react here: the chips stay as counts. */
    onToggle?: (emoji: string, mine: boolean) => void;
    /** With an emoji when asked from that emoji's chip, so the list can lead with it. */
    onShowReactors?: (emoji?: string) => void;
    /** Where the names behind the chips are read; absent where they are not offered. */
    reactorsUrl?: string;
}

/** A list row's chips: nothing at all until someone has reacted, and then the add button at the end. */
export function RowReactionChips({ reactions }: { reactions: RowReactions }) {
    return <ReactionChips {...chipProps(reactions)} onAdd={reactions.chips.length > 0 ? reactions.onToggle : undefined} />;
}

/** A detail page's one item: the add button stands with or without chips, since nothing else on the page offers it. */
export function DetailReactionChips({ reactions }: { reactions: RowReactions }) {
    return <ReactionChips {...chipProps(reactions)} onAdd={reactions.onToggle} />;
}

function chipProps(reactions: RowReactions) {
    return { chips: reactions.chips, vocabulary: reactions.vocabulary, onToggle: reactions.onToggle, onShowReactors: reactions.onShowReactors, reactorsUrl: reactions.reactorsUrl };
}

export const ICON_BUTTON =
    'inline-flex size-8 shrink-0 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';

export function ReactionChips({
    chips,
    vocabulary,
    onToggle,
    onShowReactors,
    reactorsUrl,
    onAdd,
}: {
    chips: ReactionChip[];
    vocabulary: ReactionOption[];
    /** Absent for a reader who may not post here: the chips stay, the way to change them does not. */
    onToggle?: (emoji: string, mine: boolean) => void;
    /** Absent for a reader the names are not offered to. */
    onShowReactors?: (emoji?: string) => void;
    reactorsUrl?: string;
    /** Given with a vocabulary to pick from, the add button closes the row and the row is drawn even with no chips. */
    onAdd?: (emoji: string, mine: boolean) => void;
}) {
    const add = vocabulary.length > 0 ? onAdd : undefined;
    if (chips.length === 0 && add === undefined) {
        return null;
    }

    return (
        // The attribute is the seam a verification script holds the chips by, the way the row's id names the row.
        <div data-reactions className="mt-2 flex flex-wrap items-center gap-1">
            {chips.map((chip) =>
                onToggle === undefined ? (
                    <span key={chip.emoji} className={cn(CHIP_BASE, chip.mine ? CHIP_MINE : CHIP_THEIRS)}>
                        <ReactionFace emoji={chip.emoji} face={faceOf(chip, vocabulary)} />
                        <span className="tabular-nums">{chip.count}</span>
                    </span>
                ) : (
                    <Chip key={chip.emoji} chip={chip} vocabulary={vocabulary} onToggle={onToggle} onShowReactors={onShowReactors} reactorsUrl={reactorsUrl} />
                ),
            )}
            {add !== undefined && <ReactionAdd chips={chips} vocabulary={vocabulary} onPick={add} />}
        </div>
    );
}

/** How long a tip must stay open before its names are read: focus and a passing pointer open it too. */
const READ_AFTER_MS = 250;

/**
 * The names are kept only while the chip's count and the viewer's own mark stand: a toggle moves one
 * of them at once, and a list kept past that would still name the room as it was.
 */
function Chip({
    chip,
    vocabulary,
    onToggle,
    onShowReactors,
    reactorsUrl,
}: {
    chip: ReactionChip;
    vocabulary: ReactionOption[];
    onToggle: (emoji: string, mine: boolean) => void;
    onShowReactors?: (emoji?: string) => void;
    reactorsUrl?: string;
}) {
    const t = useT();
    const [names, setNames] = useState<string | null>(null);
    const self = useRef<HTMLButtonElement>(null);
    useFocusKeptInRow(self);
    const reading = useRef<AbortController | null>(null);
    const kept = useRef<{ key: string; names: string } | null>(null);
    const pending = useRef<ReturnType<typeof setTimeout> | null>(null);
    const key = `${chip.count}|${chip.mine}`;
    const stop = () => {
        if (pending.current !== null) {
            clearTimeout(pending.current);
            pending.current = null;
        }
        reading.current?.abort();
    };
    useEffect(() => stop, []);
    useEffect(() => {
        if (chip.mine && self.current !== null) {
            playIntended(chip.emoji, self.current);
        }
    }, [chip.mine, chip.emoji]);
    const option = vocabulary.find((candidate) => candidate.emoji === chip.emoji);
    // Switched off by the site since it was given: it can be taken back but not added, so for anyone else a press names who gave it.
    const closed = option === undefined && !chip.mine;
    // Focused before the list opens: a held finger never focused the chip, and the list gives focus back to whatever held it.
    const press = useLongPress(
        () => {
            self.current?.focus({ preventScroll: true });
            onShowReactors?.(chip.emoji);
        },
        { enabled: onShowReactors !== undefined, own: true },
    );

    const button = (
        <button
            ref={self}
            type="button"
            aria-pressed={closed ? undefined : chip.mine}
            onClick={() => {
                if (closed) {
                    onShowReactors?.(chip.emoji);

                    return;
                }
                if (!chip.mine && option !== undefined) {
                    intendEffect(option.emoji, option.effect);
                }
                onToggle(chip.emoji, chip.mine);
            }}
            className={cn(CHIP_BASE, chip.mine ? CHIP_MINE : `${CHIP_THEIRS} hover:bg-accent hover:text-accent-foreground`)}
            {...press}
        >
            <ReactionFace emoji={chip.emoji} face={faceOf(chip, vocabulary)} />
            <span className="tabular-nums">{chip.count}</span>
        </button>
    );

    if (reactorsUrl === undefined) {
        return button;
    }

    // Each open aborts the last read, so a slow answer cannot land on a later open; only names are kept, so a refused or empty read is tried again.
    const read = () => {
        reading.current?.abort();
        const controller = new AbortController();
        reading.current = controller;
        void fetch(reactorsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then((response) => (response.ok ? (response.json() as Promise<{ groups?: ReactorGroup[] }>) : null))
            .then((payload) => payload?.groups?.find((candidate) => candidate.emoji === chip.emoji))
            .then((group) => {
                if (!controller.signal.aborted) {
                    const found = group === undefined ? '' : reactorNames(group, t);
                    if (found !== '') {
                        kept.current = { key, names: found };
                    }
                    setNames(found);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setNames('');
                }
            });
    };
    const open = () => {
        stop();
        if (kept.current?.key === key) {
            setNames(kept.current.names);

            return;
        }
        setNames(null);
        pending.current = setTimeout(() => {
            pending.current = null;
            read();
        }, READ_AFTER_MS);
    };

    return (
        <Tooltip
            onOpenChange={(next) => {
                if (next) {
                    open();
                } else {
                    stop();
                }
            }}
        >
            {/* Described by the tip: the names are the only way a keyboard or a screen reader has to them. */}
            <TooltipTrigger asChild>{button}</TooltipTrigger>
            {/* In the document from the moment the tip opens, so a screen reader's description exists while the names are on their way, but unseen until they arrive since a passing pointer opens the tip too. */}
            <TooltipContent className={cn('max-w-xs whitespace-normal break-words', !names && 'invisible')}>{names ?? t('Loading…')}</TooltipContent>
        </Tooltip>
    );
}

/** How many names a tip lists before the rest becomes a count; the dialog lists what the server sends. */
const TIP_NAMES = 20;

/** "Rin, Aoi and 3 more": names up to the cap, then the rest as a count. */
export function reactorNames(group: ReactorGroup, t: (key: string, replacements?: Record<string, string | number>) => string, cap = TIP_NAMES): string {
    const listed = group.members.slice(0, cap).map((member) => member.name).join(', ');
    const rest = group.count - Math.min(group.members.length, cap);

    return listed === '' ? '' : rest > 0 ? `${listed} ${t('and :count more', { count: rest })}` : listed;
}

// The transparent border is the held state's canvas: mine recolours it the way a held chip does,
// so "this one is yours" is said the same way wherever an emoji can be pressed.
const PICKER_BUTTON =
    'inline-flex items-center justify-center rounded-full border border-transparent text-lg transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';

// Three is what fits before the bar crowds the row it floats over.
const QUICK_REACTIONS = 3;

/** The first few of the site's order that are no wider than an emoji. */
export function quickReactions(vocabulary: ReactionOption[]): ReactionOption[] {
    return vocabulary.filter((option) => option.face === undefined || option.face.imageUrl !== null).slice(0, QUICK_REACTIONS);
}

/** In the site's order, with a new block wherever it turns from emoji to the site's own or back. */
export function ReactionPicker({ chips, vocabulary, onPick, size = 'picker' }: { chips: ReactionChip[]; vocabulary: ReactionOption[]; onPick: (emoji: string, mine: boolean) => void; size?: 'picker' | 'sheet' }) {
    const runs: { key: string; own: boolean; options: ReactionOption[] }[] = [];
    for (const option of vocabulary) {
        const own = option.face !== undefined;
        const run = runs.at(-1);
        if (run?.own === own) {
            run.options.push(option);
        } else {
            runs.push({ key: option.emoji, own, options: [option] });
        }
    }

    return (
        <div className={cn('flex flex-col', size === 'sheet' ? 'gap-4' : 'gap-2')}>
            {runs.map((run) => (
                <div
                    key={run.key}
                    // Four emoji to a row rather than wrapping: a set meant to be scanned should not change shape with its own length.
                    className={size === 'picker' ? 'flex flex-wrap gap-1' : run.own ? 'flex flex-wrap justify-center gap-2' : 'grid grid-cols-4 justify-items-center gap-y-2'}
                >
                    {/* In the sheet a held one keeps its own colours: written after these, they replace rather than sit under. */}
                    <ReactionPickerGrid chips={chips} vocabulary={run.options} onPick={onPick} size={size} buttonClassName={size === 'sheet' ? 'size-12 text-2xl border-input bg-muted' : undefined} />
                </div>
            ))}
        </div>
    );
}

/**
 * One source for every place an emoji is offered, so they cannot drift into different answers to
 * the same question. The buttons come loose rather than in a box: what encloses them is the caller's
 * business.
 */
export function ReactionPickerGrid({
    chips,
    vocabulary,
    onPick,
    size = 'picker',
    buttonClassName = 'size-10',
    byMouseOnly = false,
}: {
    chips: ReactionChip[];
    vocabulary: ReactionOption[];
    onPick: (emoji: string, mine: boolean) => void;
    /** How large a word or a picture is drawn. */
    size?: 'chip' | 'picker' | 'sheet';
    /** The tap target: a cursor's bar and popover work at 32–40px, a thumb's sheet wants past the 44 floor. */
    buttonClassName?: string;
    /** Out of the Tab order and a toolbar's arrows, for a set the caller hides from a screen reader. */
    byMouseOnly?: boolean;
}) {
    return (
        <>
            {vocabulary.map(({ emoji, effect, face }) => {
                const mine = chips.some((chip) => chip.emoji === emoji && chip.mine);

                return (
                    <button
                        key={emoji}
                        type="button"
                        tabIndex={byMouseOnly ? -1 : undefined}
                        data-no-stop={byMouseOnly || undefined}
                        // Nor does a press leave the keyboard standing on it.
                        onMouseDown={byMouseOnly ? (event) => event.preventDefault() : undefined}
                        aria-pressed={mine}
                        onClick={() => {
                            if (!mine) {
                                intendEffect(emoji, effect);
                            }
                            onPick(emoji, mine);
                        }}
                        className={cn(PICKER_BUTTON, buttonClassName, face?.imageUrl === null && 'w-auto px-1.5', mine && 'border-selected bg-tint/10')}
                    >
                        <ReactionFace emoji={emoji} face={face} size={size} />
                    </button>
                );
            })}
        </>
    );
}

/**
 * The first reaction moves the add button from the bar to the end of the chips, and the last one taken back takes its chip
 * away: what had the focus is then gone, and the row's add button gets it. `used` is of a control that has handed the
 * focus to an overlay of its own.
 */
function useFocusKeptInRow(control: RefObject<HTMLElement | null>, used?: RefObject<boolean>): void {
    useLayoutEffect(() => {
        const element = control.current;

        return () => {
            // eslint-disable-next-line react-hooks/exhaustive-deps -- a flag read as the control goes, not a node
            const row = element === document.activeElement || used?.current ? element?.closest('li') : null;
            if (row) {
                requestAnimationFrame(() => {
                    if (focused() === null) {
                        returnFocus(row.querySelector<HTMLElement>('[data-add-reaction]'));
                    }
                });
            }
        };
    }, [control, used]);
}

export function ReactionAdd({
    chips,
    vocabulary,
    onPick,
}: {
    chips: ReactionChip[];
    /** What this site offers, as the page was rendered with it — never a copy held in the bundle. */
    vocabulary: ReactionOption[];
    onPick: (emoji: string, mine: boolean) => void;
}) {
    const t = useT();
    // Each row's picker holds its own: pressing another row's button is an outside press to this one,
    // so one is open at a time without the page closing it from outside.
    const [open, setOpen] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    const picked = useRef(false);
    useFocusKeptInRow(trigger, picked);
    // An empty set is reactions switched off: nothing to add.
    if (vocabulary.length === 0) {
        return null;
    }

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <Tip label={t('Add a reaction')}>
                <PopoverTrigger asChild>
                    <button ref={trigger} type="button" data-add-reaction className={ICON_BUTTON}>
                        <SmilePlus className="size-4" aria-hidden />
                    </button>
                </PopoverTrigger>
            </Tip>
            {/* Portalled because the card the list stands in clips its overflow, and capped at four
                columns so a set this list does not choose cannot run off a phone's edge, nor a long one off its top. */}
            <PopoverContent side="top" align="end" aria-label={t('Reactions')} className="max-h-[min(24rem,var(--radix-popover-content-available-height))] w-max max-w-[13.5rem] overflow-y-auto">
                <ReactionPicker
                    chips={chips}
                    vocabulary={vocabulary}
                    onPick={(emoji, mine) => {
                        picked.current = true;
                        setOpen(false);
                        onPick(emoji, mine);
                    }}
                />
            </PopoverContent>
        </Popover>
    );
}
