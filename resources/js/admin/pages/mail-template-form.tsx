import { Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { Toggle } from '@/admin/components/toggle';
import { useSettingsForm } from '@/admin/use-settings-form';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';

/** App\Admin\Mail\MailTemplateSettings::editProps() */
interface Props extends ScreenProps {
    list: { label: string; url: string };
    saveUrl: string;
    /** `enabled` where the mail can be stopped; `{locale}__subject` where it has one; `{locale}__body`. */
    values: Record<string, string | boolean>;
    locales: { key: string; label: string }[];
    /** What each says, by its name. */
    variables: Record<string, string>;
}

export default function MailTemplateFormPage({ title, note, links, list, saveUrl, values, locales, variables }: Props) {
    const t = useT();
    const form = useSettingsForm(saveUrl, values);
    const text = (name: string) => ({
        value: form.valueOf(name) as string,
        onChange: (event: { target: { value: string } }) => form.change(name, event.target.value),
    });

    return (
        <div className="max-w-3xl space-y-4">
            <div>
                <Link
                    href={list.url}
                    className="-ml-1 inline-flex min-h-10 items-center gap-1 text-sm text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <ChevronLeft className="size-4" aria-hidden />
                    {list.label}
                </Link>
                <ScreenHead title={title} note={note} links={links} />
            </div>
            <form className="space-y-4" {...form.props}>
                {values.enabled !== undefined && (
                    <Panel>
                        <Toggle
                            label={t('Send this mail')}
                            on={form.valueOf('enabled') === true}
                            error={form.errors.enabled}
                            onChange={(on) => form.change('enabled', on)}
                        />
                    </Panel>
                )}
                <Panel>
                    <div className="space-y-2 text-sm">
                        <Heading as="h2" variant="section">
                            {t('Available variables')}
                        </Heading>
                        <Terms terms={Object.entries(variables).map(([name, description]) => [`{{ ${name} }}`, description])} />
                        <TemplateFormat />
                    </div>
                </Panel>
                {locales.map(({ key, label }) => (
                    <Panel key={key}>
                        <div className="space-y-6">
                            <Heading as="h2" variant="section">
                                {label}
                            </Heading>
                            {values[`${key}__subject`] !== undefined && (
                                <Field label={t('Subject')} help={t('Leave blank to use the default subject.')} error={form.errors[`${key}__subject`]}>
                                    <Input maxLength={255} {...text(`${key}__subject`)} />
                                </Field>
                            )}
                            <Field label={t('Body')} error={form.errors[`${key}__body`]}>
                                <Textarea rows={12} {...text(`${key}__body`)} />
                            </Field>
                        </div>
                    </Panel>
                ))}
                <Button type="submit" loading={form.saving}>
                    {t('Save')}
                </Button>
            </form>
        </div>
    );
}

function TemplateFormat() {
    const t = useT();

    return (
        <details>
            <summary className="min-h-11 cursor-pointer content-center focus-visible:outline-2 focus-visible:outline-ring">{t('Template format')}</summary>
            <Terms
                terms={[
                    [`{{ ${t('variable')} }}`, t('Insert a value.')],
                    ['{% if x == "1" %}…{% endif %}', t('Show a part only when a condition holds (==, !=, <, >, and, or).')],
                    ['{% for x in items %}…{% endfor %}', t('Repeat a part for each item.')],
                    ["{{ x|date('Y-m-d') }}", t('Format a date.')],
                    ["{{ x|default('-') }}", t('Use a fallback when the value is empty.')],
                ]}
            />
        </details>
    );
}

const Terms = ({ terms }: { terms: [string, string][] }) => (
    <dl className="space-y-2">
        {terms.map(([code, description]) => (
            <div key={code}>
                <dt>
                    <code className="font-mono text-xs break-all">{code}</code>
                </dt>
                <dd className="text-muted-foreground">{description}</dd>
            </div>
        ))}
    </dl>
);
