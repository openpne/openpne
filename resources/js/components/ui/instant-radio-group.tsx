import { type KeyboardEvent, type ReactNode, useId, useState } from 'react';
import { RadioCardGroup } from '@/components/ui/field';
import { RadioPill } from '@/components/ui/radio-pill';
import { useT } from '@/lib/i18n';

const STEP: Record<string, number> = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };

/**
 * A native radio is chosen by the arrow key that reaches it, which here would save every choice on
 * the way. So an arrow moves the focus alone, as in a toolbar's radio group (WAI-ARIA APG), and
 * Space or Enter chooses. A screen reader's own click and a pointer choose as they always do.
 */
function moveWithoutChoosing(event: KeyboardEvent<HTMLElement>) {
    const at = event.target;
    if (!(at instanceof HTMLInputElement) || at.type !== 'radio' || event.ctrlKey || event.altKey || event.metaKey) {
        return;
    }
    if (event.key === 'Enter') {
        event.preventDefault();
        if (!at.checked && !event.repeat) {
            at.click();
        }
        return;
    }
    const step = STEP[event.key];
    if (step === undefined) {
        return;
    }
    event.preventDefault();
    const radios = [...event.currentTarget.querySelectorAll<HTMLInputElement>('input[type="radio"]:not(:disabled)')];
    radios[(radios.indexOf(at) + step + radios.length) % radios.length]?.focus();
}

/** A choice that takes effect as it is made, with no save button. A choice that waits for one is a plain {@link RadioCardGroup}. */
export function InstantRadioGroup<T extends string>({
    legend,
    name,
    options,
    value,
    onChoose,
    disabled,
    error,
    children,
}: {
    legend: string;
    name: string;
    options: { value: T; label: ReactNode }[];
    value: T;
    onChoose: (value: T) => void;
    disabled?: boolean;
    error?: string;
    /** Shown above the choices. */
    children?: ReactNode;
}) {
    const t = useT();
    const hintId = useId();
    // One Tab leaves the group. The browser would otherwise stop at the choice made, when the focus is on another.
    const [focused, setFocused] = useState<string | null>(null);

    return (
        <RadioCardGroup legend={legend} error={error}>
            {children}
            <div className="group/choices relative" onKeyDown={moveWithoutChoosing}>
                <div className="flex flex-wrap gap-2">
                    {options.map((option) => (
                        <RadioPill
                            key={option.value}
                            name={name}
                            value={option.value}
                            checked={value === option.value}
                            disabled={disabled}
                            onChange={() => onChoose(option.value)}
                            tabIndex={focused !== null && focused !== option.value ? -1 : undefined}
                            onFocus={() => setFocused(option.value)}
                            onBlur={() => setFocused(null)}
                            aria-describedby={value === option.value ? undefined : hintId}
                            label={option.label}
                        />
                    ))}
                </div>
                {/* Laid over the space below rather than given its own: were the page to move as it goes, the click that takes the focus away would miss what it was aimed at. */}
                <p id={hintId} className="pointer-events-none absolute top-full left-0 z-10 hidden bg-card pt-0.5 text-xs text-muted-foreground group-has-[:not(:checked):focus-visible]/choices:block">
                    {t('Press Space to choose.')}
                </p>
            </div>
        </RadioCardGroup>
    );
}
