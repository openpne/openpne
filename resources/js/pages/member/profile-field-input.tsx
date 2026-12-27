import type { ReactNode } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, LabelRow } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import type { ProfileFormField } from './types';

interface Props {
    field: ProfileFormField;
    /** Checkbox: a list of option ids; every other type: a scalar string. */
    value: string | string[];
    onChange: (next: string | string[]) => void;
    error?: string;
    labelRight?: ReactNode;
    /** In the admin panel, where the browser is not to fill in the administrator's own. */
    forAdmin?: boolean;
}

// Native radio matching the Checkbox primitive's token styling (there is no separate Radio primitive).
const radioClass =
    'size-4 shrink-0 accent-selected focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background';

/** What the browser may fill in, for the ready-made fields that ask for the member's own (WCAG 1.3.5). */
const AUTOCOMPLETE: Record<string, string> = {
    op_preset_birthday: 'bday',
    op_preset_country: 'country',
    op_preset_postal_code: 'postal-code',
    op_preset_region: 'address-level1',
    op_preset_sex: 'sex',
    op_preset_telephone_number: 'tel',
};

/** Of a checkbox item the server names the option refused, as in `profile.5.0`. */
export function profileFieldError(errors: object, key: string): string | undefined {
    const found = Object.entries(errors as Record<string, string>).find(([name]) => name === key || name.startsWith(`${key}.`));

    return found?.[1];
}

/** Option ids are strings throughout, so a single string comparison drives selection state. */
export function ProfileFieldInput({ field, value, onChange, error, labelRight, forAdmin = false }: Props) {
    const t = useT();
    const id = `profile-${field.id}`;
    const autoComplete = forAdmin ? 'off' : AUTOCOMPLETE[field.name];
    const scalar = typeof value === 'string' ? value : '';
    // Not one that was deleted while the form was open: it has no box to clear.
    const selected = Array.isArray(value) ? value.filter((chosen) => field.options.some((option) => option.id === chosen)) : [];

    const toggle = (optionId: string) =>
        onChange(selected.includes(optionId) ? selected.filter((v) => v !== optionId) : [...selected, optionId]);

    // Radio/checkbox render a set of options, so they are a fieldset group rather than a single Field control.
    if (field.form_type === 'radio' || field.form_type === 'checkbox') {
        const isRadio = field.form_type === 'radio';
        const errorId = error ? `${id}-error` : undefined;
        return (
            <fieldset className="space-y-2" aria-labelledby={`${id}-legend`} aria-invalid={error ? true : undefined} aria-describedby={errorId}>
                {/* Not a legend, which stands ahead of every option and cannot take a place in the row the visibility shares.
                    aria-required is not valid on a group/fieldset, so the required cue rides the name's text: the star is
                    decorative and the translated word is sr-only. */}
                <LabelRow
                    label={
                        <span id={`${id}-legend`} className="text-sm text-foreground">
                            {field.caption}
                            {field.is_required && (
                                <>
                                    <span aria-hidden="true" className="text-destructive"> *</span>
                                    <span className="sr-only"> {t('Required')}</span>
                                </>
                            )}
                        </span>
                    }
                    right={labelRight}
                >
                    <div className="space-y-1.5">
                        {field.options.map((opt) => (
                            <label key={opt.id} className="flex items-center gap-2 text-sm text-foreground">
                                {isRadio ? (
                                    <input type="radio" name={id} value={opt.id} checked={scalar === opt.id} onChange={() => onChange(opt.id)} className={radioClass} />
                                ) : (
                                    <Checkbox value={opt.id} checked={selected.includes(opt.id)} onChange={() => toggle(opt.id)} />
                                )}
                                {opt.caption}
                            </label>
                        ))}
                    </div>
                </LabelRow>
                {field.info && !error && <p className="text-xs text-muted-foreground">{field.info}</p>}
                {error && (
                    <p id={errorId} role="alert" className="text-xs text-destructive">
                        {error}
                    </p>
                )}
            </fieldset>
        );
    }

    const control = (() => {
        switch (field.form_type) {
            case 'textarea':
                return <Textarea id={id} rows={5} value={scalar} onChange={(e) => onChange(e.target.value)} />;

            case 'select':
                return (
                    <Select id={id} autoComplete={autoComplete} value={scalar} onChange={(e) => onChange(e.target.value)}>
                        <option value="">{t('Please Select')}</option>
                        {field.options.map((opt) => (
                            <option key={opt.id} value={opt.id}>{opt.caption}</option>
                        ))}
                    </Select>
                );

            case 'date':
                return <Input id={id} type="date" emptiable={field.is_required ? undefined : field.caption} autoComplete={autoComplete} value={scalar} onChange={(e) => onChange(e.target.value)} />;

            case 'country_select':
                return (
                    <Select id={id} autoComplete={autoComplete} value={scalar} onChange={(e) => onChange(e.target.value)}>
                        <option value="">{t('Please Select')}</option>
                        {field.countries?.map((c) => (
                            <option key={c.value} value={c.value}>{c.label}</option>
                        ))}
                    </Select>
                );

            case 'region_select': {
                const groups = field.regions ?? [];
                const grouped = (groups[0]?.country ?? '') !== '';
                return (
                    <Select id={id} autoComplete={autoComplete} value={scalar} onChange={(e) => onChange(e.target.value)}>
                        <option value="">{t('Please Select')}</option>
                        {grouped
                            ? groups.map((g) => (
                                <optgroup key={g.country} label={g.country}>
                                    {g.options.map((opt) => (
                                        <option key={opt.value} value={opt.value}>{opt.label}</option>
                                    ))}
                                </optgroup>
                            ))
                            : groups[0]?.options.map((opt) => (
                                <option key={opt.value} value={opt.value}>{opt.label}</option>
                            ))}
                    </Select>
                );
            }

            case 'input':
            default:
                return <Input id={id} type="text" autoComplete={autoComplete} value={scalar} onChange={(e) => onChange(e.target.value)} />;
        }
    })();

    return (
        <Field label={field.caption} htmlFor={id} required={field.is_required} help={field.info || undefined} error={error} labelRight={labelRight}>
            {control}
        </Field>
    );
}
