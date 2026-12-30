import type { ComponentProps } from 'react';
import { FormatChoice, type HtmlOffer, type TextFormat } from '@/admin/components/format-choice';
import { LayoutChoice } from '@/admin/components/layout-choice';
import { ScreenLink, type ScreenRow } from '@/admin/components/screen-link';
import { foundPlace } from '@/admin/found-place';
import { Toggle } from '@/admin/components/toggle';
import { CheckboxField, Field, RadioCardGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioCard } from '@/components/ui/radio-card';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

export type SettingValue = string | number | boolean | string[];

interface Common {
    name: string;
    label: string;
    help: string | null;
    /** The switch without which this one has no effect. */
    partOf: string | null;
    link: ScreenRow | null;
}

/** App\Admin\Settings\SettingField, one member for each kind. */
export type SettingField =
    | (Common & { kind: 'toggle'; value: boolean })
    | (Common & { kind: 'number'; value: number; min: number; max: number })
    | (Common & { kind: 'choice' | 'layout'; value: string; options: { value: string; label: string; description?: string }[] })
    | (Common & { kind: 'checks'; value: string[]; options: { value: string; label: string }[] })
    | (Common & { kind: 'text'; value: string; required: boolean; email: boolean; placeholder: string; maxLength: number })
    | (Common & { kind: 'textarea'; value: string; rows: number; format?: HtmlOffer & { name: string; label: string; value: TextFormat } });

interface Props {
    field: SettingField;
    value: SettingValue;
    error?: string;
    disabled?: boolean;
    onChange: (value: SettingValue) => void;
    /** Of a text with a choice of format: the one chosen. */
    format?: TextFormat;
    onFormat?: (format: TextFormat) => void;
}

export function SettingControl(props: Props) {
    const { link } = props.field;

    return (
        <div id={props.field.name} className={foundPlace}>
            <Control {...props} />
            {link && (
                <ScreenLink
                    screen={link}
                    className="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring"
                >
                    {link.label}
                </ScreenLink>
            )}
        </div>
    );
}

function Control({ field, value, error, disabled, onChange, format, onFormat }: Props) {
    const t = useT();

    switch (field.kind) {
        case 'toggle':
            return <Toggle label={field.label} help={field.help} on={value === true} error={error} disabled={disabled} onChange={onChange} />;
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
        case 'checks': {
            const checked = value as string[];

            return (
                <div className="space-y-2">
                    <p className="text-sm" aria-hidden>
                        {field.label}
                    </p>
                    <RadioCardGroup legend={field.label} description={field.help} error={error}>
                        <div className="grid gap-x-4 sm:grid-cols-2">
                            {field.options.map((option) => (
                                <CheckboxField
                                    key={option.value}
                                    className="flex min-h-11 items-center"
                                    label={option.label}
                                    checked={checked.includes(option.value)}
                                    onChange={(event) =>
                                        onChange(
                                            field.options
                                                .map((each) => each.value)
                                                .filter((each) => (each === option.value ? event.target.checked : checked.includes(each))),
                                        )
                                    }
                                />
                            ))}
                        </div>
                    </RadioCardGroup>
                </div>
            );
        }
        case 'text':
            return (
                <Field label={field.label} help={field.help} error={error} required={field.required}>
                    <Input
                        type={field.email ? 'email' : 'text'}
                        placeholder={field.placeholder}
                        maxLength={field.maxLength}
                        value={String(value)}
                        onChange={(event) => onChange(event.target.value)}
                    />
                </Field>
            );
        case 'textarea':
            return (
                <Field
                    label={field.label}
                    help={field.format ? (format === 'html' ? field.format.help : t('Markdown is available.')) : field.help}
                    error={error}
                >
                    <TextareaBelow rows={field.rows} value={String(value)} onChange={(event) => onChange(event.target.value)}>
                        {field.format && format && onFormat && (
                            <FormatChoice name={field.format.name} legend={field.format.label} html={field.format} value={format} onChange={onFormat} />
                        )}
                    </TextareaBelow>
                </Field>
            );
    }
}

/** The one control <Field> names, with `children` between its label and itself. */
function TextareaBelow({ children, ...textarea }: ComponentProps<typeof Textarea>) {
    return (
        <>
            {children}
            <Textarea {...textarea} />
        </>
    );
}
