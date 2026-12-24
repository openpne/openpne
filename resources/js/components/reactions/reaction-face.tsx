import type { CSSProperties } from 'react';
import type { ReactionFace as Face, ReactionOption } from '@/lib/reactions/types';
import { cn } from '@/lib/utils';

const WORD = { chip: 'px-1.5 py-0.5 text-xs', picker: 'px-2 py-1 text-sm', sheet: 'px-2.5 py-1.5 text-base' };

const PICTURE = { chip: 'size-5', picker: 'size-7', sheet: 'size-9' };

/** An emoji takes its size from the text around it; a word and a picture from where they stand. */
export function ReactionFace({ emoji, face, size = 'chip' }: { emoji: string; face?: Face; size?: 'chip' | 'picker' | 'sheet' }) {
    if (face === undefined) {
        return <span data-reaction-face>{emoji}</span>;
    }

    return face.imageUrl === null ? (
        <span data-reaction-face className={cn('rounded-md bg-(--reaction-color) font-bold leading-tight whitespace-nowrap text-(--reaction-text-color)', WORD[size])} style={{ '--reaction-color': face.color, '--reaction-text-color': face.textColor } as CSSProperties}>
            {face.name}
        </span>
    ) : (
        <img data-reaction-face src={face.imageUrl} alt={face.name} title={face.name} className={cn('object-contain', PICTURE[size])} />
    );
}

/** The chip's own face, or the picker's for one drawn ahead of the server's answer. */
export function faceOf(chip: { emoji: string; face?: Face }, vocabulary: ReactionOption[]): Face | undefined {
    return chip.face ?? vocabulary.find((option) => option.emoji === chip.emoji)?.face;
}
