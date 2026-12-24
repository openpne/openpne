import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioCard } from '@/components/ui/radio-card';
import { Select } from '@/components/ui/select';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Zone {
    value: string;
    label: string;
    shown: boolean;
    placed: string[];
}

interface ConfigField {
    name: string;
    type: string;
    label: string;
    required: boolean;
    default: string;
    options: { value: string; label: string }[];
    help: string | null;
}

interface Kind {
    value: string;
    label: string;
    description: string;
    fields: ConfigField[];
}

/** App\Admin\Items\Gadgets; the values hold those of the kind's own fields as well. */
interface Props extends ItemFormProps<Record<string, string>> {
    pages: { value: string; label: string; zones: Zone[]; kinds: Kind[] }[];
    kindLabel: string | null;
    previousHtml: string | null;
}

export default function GadgetFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const page = props.pages.find((one) => one.value === form.values.context);
    const kind = props.isNew ? page?.kinds.find((one) => one.value === form.values.name) : page?.kinds[0];

    // Kinds share the names of fields but not what they start from.
    const chooseKind = (next: Kind | undefined, changes: Record<string, string>) =>
        form.replace((data) => ({
            ...Object.fromEntries(Object.entries(data).filter(([name]) => !name.startsWith('config_'))),
            ...changes,
            ...Object.fromEntries((next?.fields ?? []).map((field) => [field.name, field.default])),
        }));

    return (
        <ItemForm page={props} form={form}>
            <Panel>
                <div className="space-y-6">
                    {props.isNew ? (
                        <Field label={t('Gadget placement')} help={t('Which page this gadget appears on.')} error={form.errors.context} required>
                            <Select
                                value={form.values.context}
                                onChange={(event) => chooseKind(undefined, { context: event.target.value, name: '', zone: '' })}
                            >
                                {form.values.context === '' && <option value="">{t('Select an option')}</option>}
                                {props.pages.map((one) => (
                                    <option key={one.value} value={one.value}>
                                        {one.label}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    ) : (
                        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                            <dt className="text-muted-foreground">{t('Gadget placement')}</dt>
                            <dd>{page?.label}</dd>
                            <dt className="text-muted-foreground">{t('Gadget')}</dt>
                            <dd>
                                {props.kindLabel}
                                {kind?.description && <span className="block text-xs text-muted-foreground">{kind.description}</span>}
                            </dd>
                        </dl>
                    )}
                    {page && <ZoneChoice zones={page.zones} value={form.values.zone ?? ''} error={form.errors.zone} onChange={(zone) => form.change({ zone })} />}
                    {props.isNew && page && (
                        <div className="space-y-2">
                            <Required label={t('Gadget')} />
                            <RadioCardGroup legend={t('Gadget')} error={form.errors.name}>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {page.kinds.map((one) => (
                                        <RadioCard
                                            key={one.value}
                                            name="name"
                                            value={one.value}
                                            label={one.label}
                                            description={one.description}
                                            checked={form.values.name === one.value}
                                            onChange={() => chooseKind(one, { name: one.value })}
                                        />
                                    ))}
                                </div>
                            </RadioCardGroup>
                        </div>
                    )}
                </div>
            </Panel>
            {kind && (kind.fields.length > 0 || props.previousHtml) && (
                <Panel>
                    <div className="space-y-6">
                        <Heading as="h2" variant="section">
                            {t('Settings')}
                        </Heading>
                        {kind.fields.map((field) => (
                            <ConfigControl
                                key={field.name}
                                field={field}
                                value={form.values[field.name] ?? field.default}
                                error={form.errors[field.name]}
                                onChange={(value) => form.change({ [field.name]: value })}
                            />
                        ))}
                        {props.previousHtml && (
                            <Field label={t('Previous HTML')} help={t('HTML stored before this site used Markdown. It is not shown on the site.')}>
                                <Textarea rows={4} readOnly value={props.previousHtml} />
                            </Field>
                        )}
                    </div>
                </Panel>
            )}
        </ItemForm>
    );
}

/** Beside a group of its own name, which says it to a screen reader. */
const Required = ({ label }: { label: string }) => (
    <p className="text-sm" aria-hidden>
        {label}
        <span className="text-destructive"> *</span>
    </p>
);

function ConfigControl({ field, value, error, onChange }: { field: ConfigField; value: string; error?: string; onChange: (value: string) => void }) {
    if (field.type === 'radio') {
        return (
            <div className="space-y-2">
                <p className="text-sm" aria-hidden>
                    {field.label}
                </p>
                <RadioCardGroup legend={field.label} error={error}>
                    {field.options.map((option) => (
                        <RadioCard
                            key={option.value}
                            name={field.name}
                            value={option.value}
                            label={option.label}
                            checked={value === option.value}
                            onChange={() => onChange(option.value)}
                        />
                    ))}
                </RadioCardGroup>
            </div>
        );
    }
    const props = { value, onChange: (event: { target: { value: string } }) => onChange(event.target.value) };

    return (
        <Field label={field.label} help={field.help} error={error} required={field.required}>
            {field.type === 'select' ? (
                <Select {...props}>
                    {!field.options.some((option) => option.value === value) && <option value={value}>{value}</option>}
                    {field.options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
            ) : field.type === 'rich_textarea' || field.type === 'markdown' ? (
                <Textarea rows={8} {...props} />
            ) : (
                <Input {...props} />
            )}
        </Field>
    );
}

/** The areas of the page, laid out as on it, each with what it holds already. */
function ZoneChoice({ zones, value, error, onChange }: { zones: Zone[]; value: string; error?: string; onChange: (zone: string) => void }) {
    const t = useT();

    return (
        <div className="space-y-2">
            <Required label={t('Zone')} />
            <RadioCardGroup legend={t('Zone')} description={t('Click an area of the page to place the gadget.')} error={error}>
                <div className={cn('grid gap-2', zones.length > 1 && 'grid-cols-3')}>
                    {zones.map((zone) => (
                        <label
                            key={zone.value}
                            className={cn(
                                'block min-h-16 min-w-0 cursor-pointer rounded-field border border-dashed border-input p-2 text-xs transition-colors hover:border-selected/50 has-[:checked]:border-solid has-[:checked]:border-selected has-[:checked]:ring-1 has-[:checked]:ring-selected has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring',
                                { top: 'col-span-3', contents: 'col-span-2', bottom: 'col-span-3' }[zone.value],
                            )}
                        >
                            <span className="flex items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name="zone"
                                    value={zone.value}
                                    checked={value === zone.value}
                                    className="size-4 shrink-0 accent-selected outline-none"
                                    onChange={() => onChange(zone.value)}
                                />
                                {zone.label}
                            </span>
                            <span className={cn('mt-1 flex flex-wrap gap-1 text-muted-foreground', !zone.shown && 'opacity-60')}>
                                {zone.placed.length === 0 && t('(empty)')}
                                {zone.placed.map((name, index) => (
                                    <span key={index} className="rounded-sm border border-border px-1.5 py-0.5">
                                        {name}
                                    </span>
                                ))}
                            </span>
                            {!zone.shown && <span className="mt-1 block text-muted-foreground">{t('Not shown in the current layout.')}</span>}
                        </label>
                    ))}
                </div>
            </RadioCardGroup>
        </div>
    );
}
