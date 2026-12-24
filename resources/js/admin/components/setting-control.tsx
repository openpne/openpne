import { LayoutChoice } from '@/admin/components/layout-choice';
import { Toggle } from '@/admin/components/toggle';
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
    | (Common & { kind: 'choice' | 'layout'; value: string; options: { value: string; label: string; description?: string }[] });

interface Props {
    field: SettingField;
    value: SettingValue;
    error?: string;
    onChange: (value: SettingValue) => void;
}

export function SettingControl({ field, value, error, onChange }: Props) {
    switch (field.kind) {
        case 'toggle':
            return <Toggle label={field.label} help={field.help} on={value === true} error={error} onChange={onChange} />;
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
        case 'layout':
            return <LayoutChoice field={field} value={String(value)} error={error} onChange={onChange} />;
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
