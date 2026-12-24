import { useId } from 'react';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioCard } from '@/components/ui/radio-card';

export type SettingValue = string | number | boolean;

interface Common {
    name: string;
    label: string;
    help: string | null;
}

/** App\Admin\Settings\SettingField, one member for each kind. */
export type SettingField =
    | (Common & { kind: 'toggle'; value: boolean })
    | (Common & { kind: 'number'; value: number; min: number; max: number })
    | (Common & { kind: 'choice'; value: string; options: { value: string; label: string; description?: string }[] });

interface Props {
    field: SettingField;
    value: SettingValue;
    error?: string;
    onChange: (value: SettingValue) => void;
}

export function SettingControl({ field, value, error, onChange }: Props) {
    switch (field.kind) {
        case 'toggle':
            return <Toggle field={field} on={value === true} error={error} onChange={onChange} />;
        case 'number':
            return (
                <Field label={field.label} help={field.help} error={error} required>
                    <Input
                        type="number"
                        inputMode="numeric"
                        min={field.min}
                        max={field.max}
                        className="max-w-32"
                        value={String(value)}
                        onChange={(event) => onChange(event.target.value)}
                    />
                </Field>
            );
        case 'choice':
            return (
                <div className="space-y-2">
                    <p className="text-sm" aria-hidden>
                        {field.label}
                    </p>
                    <RadioCardGroup legend={field.label} description={field.help} error={error}>
                        {field.options.map((option) => (
                            <RadioCard
                                key={option.value}
                                name={field.name}
                                value={option.value}
                                label={option.label}
                                description={option.description}
                                checked={value === option.value}
                                onChange={() => onChange(option.value)}
                            />
                        ))}
                    </RadioCardGroup>
                </div>
            );
    }
}

function Toggle({ field, on, error, onChange }: { field: Common; on: boolean; error?: string; onChange: (value: boolean) => void }) {
    const id = useId();
    const note = error ?? field.help;

    return (
        <div>
            <label className="flex min-h-11 cursor-pointer items-center justify-between gap-4 text-sm">
                {field.label}
                <span className="relative inline-flex shrink-0">
                    <input
                        type="checkbox"
                        role="switch"
                        className="peer sr-only"
                        checked={on}
                        aria-invalid={error ? true : undefined}
                        aria-describedby={note ? `${id}-note` : undefined}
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
                        className="h-6 w-11 rounded-full bg-field-border transition-colors after:absolute after:top-0.5 after:left-0.5 after:size-5 after:rounded-full after:bg-background after:shadow after:transition-transform peer-checked:bg-primary peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2 peer-focus-visible:ring-offset-background"
                    />
                </span>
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
