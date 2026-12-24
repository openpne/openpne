import { useId } from 'react';
import { cn } from '@/lib/utils';

interface Props {
    label: string;
    help?: string | null;
    on: boolean;
    error?: string;
    disabled?: boolean;
    onChange: (value: boolean) => void;
}

/** A switch on a line of its own, with its name before it. */
export function Toggle({ label, help, on, error, disabled, onChange }: Props) {
    const id = useId();
    const note = error ?? help;

    return (
        <div>
            <label className="flex min-h-11 cursor-pointer items-center justify-between gap-4 text-sm has-disabled:cursor-not-allowed has-disabled:opacity-50">
                {label}
                <Switch
                    on={on}
                    disabled={disabled}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={note ? `${id}-note` : undefined}
                    onChange={onChange}
                />
            </label>
            {note && (
                <p
                    id={`${id}-note`}
                    role={error ? 'alert' : undefined}
                    className={error ? 'text-xs text-destructive' : 'pr-14 text-xs text-muted-foreground'}
                >
                    {note}
                </p>
            )}
        </div>
    );
}

interface SwitchProps {
    on: boolean;
    disabled?: boolean;
    onChange: (value: boolean) => void;
    className?: string;
    'aria-label'?: string;
    'aria-invalid'?: true;
    'aria-describedby'?: string;
}

/** For inside a label, or with an `aria-label`. */
export function Switch({ on, onChange, className, ...aria }: SwitchProps) {
    return (
        <span className={cn('relative inline-flex shrink-0', className)}>
            <input
                type="checkbox"
                role="switch"
                className="peer absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                checked={on}
                {...aria}
                onChange={(event) => onChange(event.target.checked)}
                onKeyDown={(event) => {
                    // On a switch Enter would send the form.
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        onChange(!on);
                    }
                }}
            />
            <span
                aria-hidden
                className="pointer-events-none h-6 w-11 rounded-full bg-field-border transition-colors after:absolute after:top-0.5 after:left-0.5 after:size-5 after:rounded-full after:bg-background after:shadow after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2 peer-focus-visible:ring-offset-background"
            />
        </span>
    );
}
