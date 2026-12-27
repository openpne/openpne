import { Plus, X } from 'lucide-react';
import { flushSync } from 'react-dom';
import { useRef, type ClipboardEvent, type KeyboardEvent, type ReactNode } from 'react';
import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { SortableList } from '@/admin/components/sortable-list';
import { Toggle } from '@/admin/components/toggle';
import { type Labels, pastedRows, pasteLabels } from '@/admin/option-lines';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { RadioPill } from '@/components/ui/radio-pill';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { focusAfterRemoval, pressOnce } from '@/lib/return-focus';

interface Choice {
    value: string;
    label: string;
}

/** One not stored yet has a negative id. */
type Option = { id: number; caption_ja: string; caption_en: string };

type Values = {
    creation_mode?: 'preset' | 'custom';
    preset_key?: string;
    caption_ja: string;
    caption_en: string;
    info_ja: string;
    info_en: string;
    name?: string;
    form_type?: string;
    value_type?: string;
    value_regexp?: string;
    value_min?: string;
    value_max?: string;
    is_unique?: boolean;
    options?: Option[];
    /** Sent with changed ones, so that what another administrator has set since is told from what was changed here. */
    options_were?: Option[];
    removed_options?: number[];
    is_required: boolean;
    is_disp_regist: boolean;
    is_disp_config: boolean;
    is_disp_search: boolean;
    is_public_web: boolean;
    is_edit_public_flag: boolean;
    is_admin_editable: boolean;
    default_visibility: number;
};

/** App\Admin\Items\Profiles */
interface Props extends ItemFormProps<Values> {
    /** Of a preset that is there already, whose structure is the catalog's. */
    locked: { name: string; formType: string; choices: string[] } | null;
    presets: (Choice & { caption_ja: string; caption_en: string })[];
    formTypes: Choice[];
    textTypes: string[];
    optionTypes: string[];
    boundedTypes: string[];
    valueTypes: Choice[];
    regions: Choice[];
    visibilities: { value: number; label: string }[];
}

export default function ProfileFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const { values, errors } = form;
    const isPreset = props.isNew && values.creation_mode === 'preset';
    const formType = values.form_type ?? '';
    const changeType = (type: string) => {
        const isText = (one: string) => props.textTypes.includes(one);
        form.change({
            form_type: type,
            // A pattern is for either kind of text; what a value is does not carry over to anything else.
            ...(!(isText(type) && isText(formType)) && {
                value_type: type === props.values.form_type ? props.values.value_type : 'string',
            }),
        });
    };
    const isRegion = formType === 'region_select';
    const isDate = formType === 'date';
    const toggle = (name: 'is_required' | 'is_unique' | 'is_disp_regist' | 'is_disp_config' | 'is_disp_search' | 'is_public_web' | 'is_edit_public_flag' | 'is_admin_editable') => ({
        on: values[name] ?? false,
        error: errors[name],
        onChange: (on: boolean) => form.change({ [name]: on }),
    });

    return (
        <ItemForm page={props} form={form}>
            {props.isNew && (
                <Section title={t('Creation mode')}>
                    <RadioCardGroup legend={t('Creation mode')} error={errors.creation_mode}>
                        <div className="flex flex-wrap gap-2">
                            {(['preset', 'custom'] as const).map((mode) => (
                                <RadioPill
                                    key={mode}
                                    name="creation_mode"
                                    value={mode}
                                    label={mode === 'preset' ? t('From preset') : t('Custom field')}
                                    disabled={mode === 'preset' && props.presets.length === 0}
                                    checked={values.creation_mode === mode}
                                    onChange={() => form.change({ creation_mode: mode })}
                                />
                            ))}
                        </div>
                    </RadioCardGroup>
                    {isPreset && (
                        <Field label={t('Preset')} error={errors.preset_key} required>
                            <Select
                                value={values.preset_key}
                                onChange={(event) => {
                                    const preset = props.presets.find((one) => one.value === event.target.value);
                                    form.change({
                                        preset_key: event.target.value,
                                        ...(preset && { caption_ja: preset.caption_ja, caption_en: preset.caption_en }),
                                    });
                                }}
                            >
                                {values.preset_key === '' && <option value="">{t('Select an option')}</option>}
                                {props.presets.map((preset) => (
                                    <option key={preset.value} value={preset.value}>
                                        {preset.label}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                    )}
                </Section>
            )}
            <Section title={t('Caption & description')}>
                <div className="grid gap-6 sm:grid-cols-2">
                    <Field label={t('Caption (Japanese)')} error={errors.caption_ja} required>
                        <Input {...form.field('caption_ja')} />
                    </Field>
                    <Field label={t('Caption (English)')} help={t('Left empty, the Japanese one is shown.')} error={errors.caption_en}>
                        <Input {...form.field('caption_en')} />
                    </Field>
                    <Field label={t('Description (Japanese)')} error={errors.info_ja}>
                        <Textarea rows={3} {...form.field('info_ja')} />
                    </Field>
                    <Field label={t('Description (English)')} error={errors.info_en}>
                        <Textarea rows={3} {...form.field('info_en')} />
                    </Field>
                </div>
            </Section>
            {props.locked && (
                <Section
                    title={t('Field structure')}
                    note={t('The structure of a preset field cannot be changed here.')}
                >
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                        <dt className="text-muted-foreground">{t('Field Name (ASCII)')}</dt>
                        <dd className="min-w-0 break-words">{props.locked.name}</dd>
                        <dt className="text-muted-foreground">{t('Form Type')}</dt>
                        <dd>{props.locked.formType}</dd>
                        {props.locked.choices.length > 0 && (
                            <>
                                <dt className="text-muted-foreground">{t('Options')}</dt>
                                <dd className="min-w-0 break-words">{props.locked.choices.join(' / ')}</dd>
                            </>
                        )}
                    </dl>
                </Section>
            )}
            {!isPreset && !props.locked && (
                <Section title={t('Field structure')}>
                    <div className="grid gap-6 sm:grid-cols-2">
                        <Field label={t('Field Name (ASCII)')} help={t('A name for the system, such as hobby. Members do not see it.')} error={errors.name} required>
                            <Input autoCapitalize="none" spellCheck={false} {...form.field('name')} />
                        </Field>
                        <Field label={t('Form Type')} error={errors.form_type} required>
                            {/* A country code is no value type of a text field, nor the other way about. */}
                            <Select value={formType} onChange={(event) => changeType(event.target.value)}>
                                {!props.formTypes.some((type) => type.value === formType) && <option value={formType}>{formType}</option>}
                                <Choices of={props.formTypes} />
                            </Select>
                        </Field>
                        {(isRegion || props.textTypes.includes(formType)) && (
                            <Field label={t('Value Type')} error={errors.value_type} required>
                                <Select {...form.field('value_type')}>
                                    <Choices of={isRegion ? props.regions : props.valueTypes} />
                                </Select>
                            </Field>
                        )}
                        {values.value_type === 'regexp' && props.textTypes.includes(formType) && (
                            <Field label={t('Regexp Pattern')} error={errors.value_regexp}>
                                <Input placeholder="/^\d{3}-\d{4}$/" autoCapitalize="none" spellCheck={false} {...form.field('value_regexp')} />
                            </Field>
                        )}
                        {props.boundedTypes.includes(formType) && (
                            <>
                                <Field
                                    label={isDate ? t('Min Date') : t('Min Length')}
                                    help={isDate ? t('Earliest date that can be entered (YYYY-MM-DD).') : t('Minimum number of characters.')}
                                    error={errors.value_min}
                                >
                                    <Input placeholder={isDate ? 'YYYY-MM-DD' : undefined} inputMode={isDate ? undefined : 'numeric'} {...form.field('value_min')} />
                                </Field>
                                <Field
                                    label={isDate ? t('Max Date') : t('Max Length')}
                                    help={isDate ? t('Latest date that can be entered (YYYY-MM-DD).') : t('Maximum number of characters.')}
                                    error={errors.value_max}
                                >
                                    <Input placeholder={isDate ? 'YYYY-MM-DD' : undefined} inputMode={isDate ? undefined : 'numeric'} {...form.field('value_max')} />
                                </Field>
                            </>
                        )}
                    </div>
                </Section>
            )}
            {!isPreset && values.options && (props.locked || props.optionTypes.includes(formType)) && (
                <Options
                    options={values.options}
                    errors={errors}
                    onChange={(options, removed) =>
                        form.change({ options, options_were: props.values.options, ...(removed && { removed_options: [...(values.removed_options ?? []), removed] }) })
                    }
                />
            )}
            <Section title={t('Public range')}>
                <Toggle label={t('Members may show it to the whole web')} {...toggle('is_public_web')} />
                <Toggle label={t('Members choose who sees it')} {...toggle('is_edit_public_flag')} />
                <Field
                    label={t('Default visibility')}
                    help={t('Where members do not choose, everyone has this. Where they do, it holds until they change it.')}
                    error={errors.default_visibility}
                    required
                >
                    <Select value={values.default_visibility} onChange={(event) => form.change({ default_visibility: Number(event.target.value) })}>
                        {props.visibilities.map((one) => (
                            <option key={one.value} value={one.value}>
                                {one.label}
                            </option>
                        ))}
                    </Select>
                </Field>
            </Section>
            <Section title={t('Who may edit')}>
                <Toggle
                    label={t('Administrators may edit')}
                    help={t('Members see “Administrators can also change this.” where they enter it, and are told in their notifications each time an administrator changes it.')}
                    {...toggle('is_admin_editable')}
                />
            </Section>
            <Section title={t('Display targets')}>
                <Toggle label={t('Show on Registration')} {...toggle('is_disp_regist')} />
                <Toggle label={t('Show on Edit')} {...toggle('is_disp_config')} />
                <Toggle label={t('Show on Search')} {...toggle('is_disp_search')} />
            </Section>
            <Section title={t('Constraints')}>
                <Toggle label={t('Required')} {...toggle('is_required')} />
                {!isPreset && !props.locked && <Toggle label={t('Unique')} {...toggle('is_unique')} />}
            </Section>
        </ItemForm>
    );
}

const Section = ({ title, note, children }: { title: string; note?: string; children: ReactNode }) => (
    <Panel>
        <div className="space-y-4">
            <div>
                <Heading as="h2" variant="section">
                    {title}
                </Heading>
                {note && <p className="text-xs text-muted-foreground">{note}</p>}
            </div>
            {children}
        </div>
    </Panel>
);

const Choices = ({ of }: { of: Choice[] }) =>
    of.map((choice) => (
        <option key={choice.value} value={choice.value}>
            {choice.label}
        </option>
    ));

/** What members choose from, stored with the rest of the form. */
function Options({
    options,
    errors,
    onChange,
}: {
    options: Option[];
    errors: Partial<Record<string, string>>;
    onChange: (options: Option[], removed?: number) => void;
}) {
    const t = useT();
    const confirm = useConfirm();
    const list = useRef<HTMLDivElement>(null);

    const addButton = useRef<HTMLButtonElement>(null);

    const blank = (index = 0): Option => ({ id: Math.min(0, ...options.map((option) => option.id)) - 1 - index, caption_ja: '', caption_en: '' });
    const focusLabel = (index: number, name: keyof Labels) => list.current?.querySelectorAll<HTMLElement>(`[data-label="${name}"]`)[index]?.focus();
    /** Drawn before the focus moves, and the focus moved before the next key arrives, however slow the machine. */
    const changeAndFocus = (next: Option[], index: number, name: keyof Labels) => {
        flushSync(() => onChange(next));
        focusLabel(index, name);
    };
    /** The last paste: the browser cannot take back what it did not write, and would undo in another label. */
    const pasted = useRef<{ from: Option[]; to: string; index: number; name: keyof Labels } | null>(null);
    const add = (name: keyof Labels = 'caption_ja') => {
        changeAndFocus([...options, blank()], options.length, name);
    };
    // Enter goes down the column, as in a spreadsheet; the browser would save the form half written.
    const goDown = (event: KeyboardEvent<HTMLInputElement>, index: number, name: keyof Labels) => {
        const last = pasted.current;
        if (last !== null && event.key.toLowerCase() === 'z' && (event.ctrlKey || event.metaKey) && !event.shiftKey && JSON.stringify(options) === last.to) {
            event.preventDefault();
            pasted.current = null;
            changeAndFocus(last.from, last.index, last.name);
            return;
        }
        if (event.key !== 'Enter' || event.ctrlKey || event.metaKey || event.nativeEvent.isComposing || event.keyCode === 229) {
            return;
        }
        event.preventDefault();
        if (index < options.length - 1) {
            focusLabel(index + 1, name);
        } else if (!event.repeat && event.currentTarget.value.trim() !== '') {
            add(name);
        }
    };
    const paste = (event: ClipboardEvent<HTMLInputElement>, index: number, name: keyof Labels) => {
        const rows = pastedRows(event.clipboardData.getData('text/plain'), name);
        if (rows === null) {
            return;
        }
        event.preventDefault();
        const { value, selectionStart, selectionEnd } = event.currentTarget;
        const at = { index, name, before: value.slice(0, selectionStart ?? value.length), after: value.slice(selectionEnd ?? value.length) };
        const { options: next, last } = pasteLabels(options, at, rows, blank);
        pasted.current = { from: options, to: JSON.stringify(next), index, name };
        changeAndFocus(next, last, name);
    };
    const remove = async (option: Option, opener: HTMLElement) => {
        const stored = option.id > 0;
        if (
            !stored ||
            (await confirm({
                title: t('Delete :name?', { name: nameOf(option) }),
                description: t('Members who chose it are left without that choice. It takes effect when you save.'),
                confirmLabel: t('Delete'),
                danger: true,
                whole: true,
                opener,
            }))
        ) {
            onChange(
                options.filter((one) => one.id !== option.id),
                stored ? option.id : undefined,
            );
            focusAfterRemoval(() => list.current?.querySelectorAll<HTMLElement>('[data-remove]'), options.indexOf(option), () => addButton.current);
        }
    };
    const nameOf = (option: Option) => option.caption_ja || option.caption_en || t('Option');

    return (
        <Panel flush>
            <div className="border-b border-border px-4 py-3">
                <Heading as="h2" variant="section">
                    {t('Options')}
                </Heading>
                <p className="text-xs text-muted-foreground">{t('Enter goes on to the next option. Several lines pasted into a label become an option each.')}</p>
                {errors.options && (
                    <p role="alert" className="text-xs text-destructive">
                        {errors.options}
                    </p>
                )}
            </div>
            {options.length === 0 && <p className="px-4 py-6 text-center text-sm text-muted-foreground">{t('No options yet')}</p>}
            <div ref={list}>
                <SortableList
                    items={options}
                    nameOf={nameOf}
                    onMove={(from, to) => {
                        const next = [...options];
                        next.splice(to, 0, ...next.splice(from, 1));
                        onChange(next);
                    }}
                >
                    {(option, handle, index) => (
                        <div className="flex items-start gap-2 py-2 pr-2 pl-1">
                            {handle || <span className="w-2" />}
                            <div className="grid min-w-0 flex-1 gap-2 sm:grid-cols-2">
                                {(['caption_ja', 'caption_en'] as const).map((name) => {
                                    const label = name === 'caption_ja' ? t('Label (Japanese)') : t('Label (English)');

                                    return (
                                        <Field key={name} error={errors[`options.${index}.${name}`]}>
                                            <Input
                                                aria-label={`${label} ${index + 1}`}
                                                placeholder={label}
                                                data-label={name}
                                                value={option[name]}
                                                onKeyDown={(event) => goDown(event, index, name)}
                                                onPaste={(event) => paste(event, index, name)}
                                                onChange={(event) =>
                                                    onChange(options.map((one) => (one.id === option.id ? { ...one, [name]: event.target.value } : one)))
                                                }
                                            />
                                        </Field>
                                    );
                                })}
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                data-remove
                                aria-label={t('Delete :name', { name: nameOf(option) })}
                                onKeyDown={pressOnce}
                                onClick={(event) => void remove(option, event.currentTarget)}
                            >
                                <X className="size-5" aria-hidden />
                            </Button>
                        </div>
                    )}
                </SortableList>
            </div>
            <div className="border-t border-border px-4 py-3">
                <Button ref={addButton} type="button" variant="outline" size="sm" onKeyDown={pressOnce} onClick={() => add()}>
                    <Plus className="size-4" aria-hidden />
                    {t('Add an option')}
                </Button>
            </div>
        </Panel>
    );
}
