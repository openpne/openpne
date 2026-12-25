import { Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { SaveBar } from '@/admin/components/save-bar';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { Toggle } from '@/admin/components/toggle';
import { sameValue, useSettingsForm } from '@/admin/use-settings-form';
import { useConfirm } from '@/components/confirm-dialog';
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
    /** The standard subjects and bodies, by the same names. */
    defaults: Record<string, string>;
    locales: { key: string; label: string }[];
    /** What each says, by its name. */
    variables: Record<string, string>;
}

export default function MailTemplateFormPage({ title, note, links, list, saveUrl, values, defaults, locales, variables }: Props) {
    const t = useT();
    const confirm = useConfirm();
    const form = useSettingsForm(saveUrl, values);
    const text = (name: string) => ({
        value: form.valueOf(name) as string,
        onChange: (event: { target: { value: string } }) => form.change(name, event.target.value),
    });

    const standard = (locale: string) => Object.keys(defaults).filter((name) => name.startsWith(`${locale}__`));
    const isStandard = (locale: string) => standard(locale).every((name) => sameValue(form.valueOf(name), defaults[name] ?? ''));
    const restore = async (locale: string) => {
        const sure = await confirm({
            title: t('Go back to the standard text?'),
            description: t('The subject and body in this language are replaced here. Nothing changes on the site until you save.'),
            confirmLabel: t('Back to the standard text'),
        });
        if (sure) {
            standard(locale).forEach((name) => form.change(name, defaults[name] ?? ''));
        }
    };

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
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Heading as="h2" variant="section">
                                    {label}
                                </Heading>
                                {/* Not `disabled`, which would drop the focus as soon as the texts are back. */}
                                <Button
                                    variant="outline"
                                    size="sm"
                                    aria-label={`${t('Back to the standard text')}: ${label}`}
                                    aria-disabled={isStandard(key)}
                                    tone={isStandard(key) ? 'muted' : 'default'}
                                    onClick={() => !isStandard(key) && void restore(key)}
                                >
                                    {t('Back to the standard text')}
                                </Button>
                            </div>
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
                <SaveBar unsaved={form.unsaved} saving={form.saving} />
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
