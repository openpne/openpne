import { cva, type VariantProps } from 'class-variance-authority';
import { X } from 'lucide-react';
import { type ComponentProps, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

const inputVariants = cva(
    // text-base on mobile: a <16px control makes iOS Safari auto-zoom on focus, and the
    // zoom persists across Inertia's SPA navigations (page looks cut off on the right).

    // min-w-0 so `w-full` is the last word on the width: the date/time widgets carry an
    // intrinsic minimum that would otherwise push the field past its column.
    'flex min-h-11 w-full min-w-0 border border-field-border bg-field px-3 py-2 text-base text-foreground shadow-sm transition-colors placeholder:text-muted-foreground focus-visible:border-ring focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 aria-[invalid=true]:border-destructive aria-[invalid=true]:ring-2 aria-[invalid=true]:ring-destructive/30 md:text-sm',
    {
        variants: {
            variant: {
                default: 'rounded-field',
                // The right padding keeps the text clear of a SearchSubmitButton laid over the field.
                search: 'rounded-full pl-5 pr-11 pointer-coarse:pr-15',
                pill: 'rounded-full px-5',
                // Not a `read-only:` variant on the base: `:read-only` also matches a disabled input.
                readonly: 'rounded-field bg-muted text-muted-foreground',
            },
        },
        defaultVariants: { variant: 'default' },
    },
);

type Props = ComponentProps<'input'> &
    VariantProps<typeof inputVariants> & {
        /** A date or time field that may be left empty: what it is called, for the button that empties it on a phone. */
        emptiable?: string;
    };

const PICKER_TYPES = new Set(['date', 'time', 'datetime-local', 'month', 'week']);

export function Input({ className, variant, emptiable, ...props }: Props) {
    if (props.type !== undefined && PICKER_TYPES.has(props.type)) {
        return <PickerInput className={cn(inputVariants({ variant }), className)} emptiable={emptiable} {...props} />;
    }

    return <input className={cn(inputVariants({ variant }), className)} {...props} />;
}

function PickerInput({ className, emptiable, value, ref, ...props }: Omit<Props, 'variant'>) {
    const input = useRef<HTMLInputElement>(null);
    useImperativeHandle(ref, () => input.current!);
    // iOS puts today in an empty field as soon as it is touched, and its picker's reset goes back to the `value` attribute.
    // React keeps that attribute at the present value of a controlled input, so the value is set here instead.
    useLayoutEffect(() => {
        if (value !== undefined && input.current!.value !== String(value)) {
            input.current!.value = String(value);
        }
    });
    const canEmpty = emptiable !== undefined && !props.disabled && value !== undefined && value !== '';
    // The button outlives what it empties: for a second tap, which would land in the field and fill it again, and for as long
    // as the keyboard is on it, which would lose its place.
    const [lingers, setLingers] = useState(false);
    const empty = () => {
        // Past React's own setter on the element, which would take the event for no change.
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input.current, '');
        input.current!.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const field = (
        <input
            ref={input}
            className={cn(
                // iOS Safari gives a date or time field its own minimum width and lays the padding outside the
                // width, so the field runs past its column. appearance-none puts the box back under this
                // stylesheet, and the value part is left-aligned to sit like every other input's text.
                // A phone then shows no icon, and iOS an empty field as a blank box that reads as one to type in, so the field
                // brings its own. A tablet's browser may draw a button all the same: it lies unseen over the icon, so that a tap there opens it.
                'appearance-none handheld:relative handheld:pr-10 [&::-webkit-date-and-time-value]:text-left handheld:[&::-webkit-calendar-picker-indicator]:absolute handheld:[&::-webkit-calendar-picker-indicator]:inset-y-0 handheld:[&::-webkit-calendar-picker-indicator]:right-0 handheld:[&::-webkit-calendar-picker-indicator]:h-full handheld:[&::-webkit-calendar-picker-indicator]:w-11 handheld:[&::-webkit-calendar-picker-indicator]:p-0 handheld:[&::-webkit-calendar-picker-indicator]:opacity-0',
                !canEmpty && 'handheld:picker-icon',
                className,
            )}
            {...props}
        />
    );

    // The wrapper is there while the field is empty too: put in later, it would make the field anew under an open picker.
    return emptiable === undefined ? (
        field
    ) : (
        <div className="relative min-w-0">
            {field}
            {(canEmpty || lingers) && <EmptyButton field={emptiable} done={!canEmpty} onClick={empty} onLinger={setLingers} />}
        </div>
    );
}

function EmptyButton({ field, done, onClick, onLinger }: { field: string; done: boolean; onClick: () => void; onLinger: (lingers: boolean) => void }) {
    const t = useT();
    const button = useRef<HTMLButtonElement>(null);
    const press = () => {
        onLinger(true);
        onClick();
        setTimeout(() => {
            if (!button.current?.matches(':focus-visible')) {
                onLinger(false);
            }
        }, 500);
    };

    return (
        <button
            ref={button}
            type="button"
            aria-label={t('Empty :field', { field })}
            onClick={press}
            // Taken away before the focus has arrived elsewhere, it would send a dialog's focus back to the start.
            onBlur={() => setTimeout(() => onLinger(false))}
            className="absolute inset-y-0 right-0 hidden w-11 items-center justify-center rounded-field text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring handheld:flex"
        >
            {!done && <X aria-hidden="true" className="size-5" />}
        </button>
    );
}

export { inputVariants };
