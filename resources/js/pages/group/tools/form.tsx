import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, type ReactNode, useMemo, useState } from 'react';
import { Check, Copy } from 'lucide-react';
import { Card } from '@/components/card';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { useCopyLink } from '@/lib/use-copy-link';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { type Finding, findings, takeHtml } from './check';
import { siteStore, tryingStore } from './store';
import { type Person, ToolFrame } from './tool-frame';
import type { ToolRow } from './types';

interface FormProps extends PageProps {
    group: CommunitySummary;
    tool: (ToolRow & { html: string; hasPrevious: boolean; canBeAsShipped: boolean }) | null; // null = placing a new one
    brief: string;
    wishes: string[]; // of the shipped one it began as
    me: Person;
    people: Person[];
}

export default function GroupToolForm() {
    const t = useT();
    const confirm = useConfirm();
    const { group, tool, brief, wishes, me, people } = usePage<FormProps>().props;
    const [wish, setWish] = useState('');
    const [answer, setAnswer] = useState('');
    const [faults, setFaults] = useState<string[]>([]);
    const form = useForm({ name: tool?.name ?? '', html: tool?.html ?? '' });
    useUnsavedGuard(form.isDirty || wish !== '');
    // A change is tried on a copy of what the group has written, as it has to go on working with that.
    const store = useMemo(() => tryingStore(me, tool === null ? undefined : () => siteStore(`/groups/${group.id}/tools/${tool.id}`).list()), [me, form.data.html]); // eslint-disable-line react-hooks/exhaustive-deps
    const found = form.data.html === '' ? [] : findings(form.data.html);
    const isPage = form.data.html !== '' && !found.includes('not-html');

    const words: Record<Finding, string> = {
        'not-html': t('This is not HTML. Paste the whole of what the AI answered.'),
        cut: t('It seems to be cut off before its end. Copy the whole answer again.'),
        outside: t('It loads something from another site, which does not work here.'),
        storage: t('It keeps things in the browser, which does not work here. Records go through openpne.add().'),
        dialog: t('It uses confirm() or prompt(), which do not work here. Use openpne.confirm() or a field on the page.'),
        fence: '',
    };
    const problems = [...found.map((one) => words[one]), ...faults];

    const paste = (text: string) => {
        setAnswer(text);
        setFaults([]);
        form.setData('html', takeHtml(text));
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(tool === null ? `/groups/${group.id}/tools` : `/groups/${group.id}/tools/${tool.id}/edit`);
    };
    const restore = async (shipped: boolean) => {
        if (await confirm({ title: shipped ? t('Go back to how the mini app was at first?') : t('Go back to how the mini app was before the last change?'), description: t('What everyone has written in it stays.'), confirmLabel: t('Go back') })) {
            router.post(`/groups/${group.id}/tools/${tool!.id}/restore`, { shipped });
        }
    };
    const forAi = tool === null ? `${brief}${wish.trim()}\n` : `${brief}${t('Change the page below as follows, and give the whole of it again. Keep the shape of the records, as people have already written some.')}\n\n${wish.trim()}\n\n\`\`\`html\n${tool.html}\n\`\`\`\n`;

    const title = tool === null ? t('Make your own mini app') : t('Customize ":name"', { name: tool.name });
    const nameAndSend = (
        <>
            <Field label={t('Name of the mini app')} error={form.errors.name}>
                <Input value={form.data.name} maxLength={100} required onChange={(event) => form.setData('name', event.target.value)} />
            </Field>
            <FormActions>
                <Button type="submit" loading={form.processing}>
                    {tool === null ? t('Add it to :name', { name: group.name }) : t('Save')}
                </Button>
                {tool?.hasPrevious === true && (
                    <Button variant="ghost" onClick={() => void restore(false)}>
                        {t('Go back to before the last change')}
                    </Button>
                )}
                {tool?.canBeAsShipped === true && (
                    <Button variant="ghost" onClick={() => void restore(true)}>
                        {t('Go back to how it was at first')}
                    </Button>
                )}
            </FormActions>
        </>
    );

    return (
        <>
            <Head title={`${title} - ${group.name}`} />
            <Heading variant="page">{title}</Heading>
            <p className="px-1 text-sm text-muted-foreground">{tool === null ? t('The AI you use, such as ChatGPT, Claude or Gemini, makes it, and you add it here.') : t('The AI you use, such as ChatGPT, Claude or Gemini, changes it. What everyone has written stays.')}</p>

            <Step number={1} title={tool === null ? t('Write what you want') : t('Write what to change')}>
                <Field label={tool === null ? t('What the mini app is for') : t('What to change')} help={tool === null ? t('For example: who cleans the hall each week, in turn, with a mark when it is done.') : undefined}>
                    <Textarea rows={3} maxLength={2000} value={wish} onChange={(event) => setWish(event.target.value)} />
                </Field>
                {wishes.length > 0 && (
                    <div className="space-y-2">
                        <p className="text-sm text-muted-foreground">{t('For example:')}</p>
                        <div className="flex flex-wrap gap-2">
                            {wishes.map((one) => (
                                <Button key={one} variant="outline" onClick={() => setWish(one)}>
                                    <span className="text-left whitespace-normal">{one}</span>
                                </Button>
                            ))}
                        </div>
                    </div>
                )}
                <CopyForAi text={forAi} disabled={wish.trim() === ''} />
            </Step>

            <Step number={2} title={t('Paste what was made')}>
                <Field label={t("The AI's answer, or HTML you wrote")} error={form.errors.html} help={tool === null ? undefined : t('Leave it empty to change the name alone.')}>
                    <Textarea rows={6} spellCheck={false} autoCapitalize="off" value={answer} onChange={(event) => (event.target.value === '' ? (setAnswer(''), setFaults([]), form.setData('html', tool?.html ?? '')) : paste(event.target.value))} />
                </Field>
                {answer !== '' && problems.length > 0 && (
                    <div role="status" className="space-y-2 rounded-field border border-border bg-muted p-3 text-sm">
                        <p>{t('Tell the AI this, and paste its new answer:')}</p>
                        <ul className="list-disc space-y-1 pl-5 wrap-anywhere">
                            {problems.map((one) => (
                                <li key={one}>{one}</li>
                            ))}
                        </ul>
                        {isPage && <CopyForAi text={`${t('This did not work. Correct it and give the whole HTML again.')}\n\n${problems.map((one) => `- ${one}`).join('\n')}\n`} label={t('Copy this for the AI')} />}
                    </div>
                )}
            </Step>

            {/* A tool as it stands is not run here: this is also the way to put one right that hangs. */}
            {tool !== null && answer === '' && (
                <form onSubmit={submit} className="space-y-4">
                    {nameAndSend}
                </form>
            )}

            {isPage && answer !== '' && (
                <Step number={3} title={tool === null ? t('Try it and add it') : t('Try it and save it')}>
                    <p className="text-sm text-muted-foreground">{tool === null ? t('Nothing you enter here is kept or seen by anyone.') : t('You are trying it on a copy of what everyone has written. Nothing you enter here is kept.')}</p>
                    <Card>
                        <ToolFrame key={form.data.html} name={t('Trying the mini app')} html={form.data.html} store={store} me={me} people={people} onFault={(text) => setFaults((before) => (before.includes(text) || before.length >= 5 ? before : [...before, text]))} />
                    </Card>
                    <form onSubmit={submit} className="space-y-4">
                        {nameAndSend}
                    </form>
                </Step>
            )}
        </>
    );
}

function Step({ number, title, children }: { number: number; title: string; children: ReactNode }) {
    return (
        <Panel title={`${number}. ${title}`} bodyClassName="space-y-4">
            {children}
        </Panel>
    );
}

function CopyForAi({ text, disabled = false, label }: { text: string; disabled?: boolean; label?: string }) {
    const t = useT();
    const { ack, copy } = useCopyLink();

    return (
        <div className="space-y-2">
            <Button variant={label === undefined ? 'default' : 'outline'} disabled={disabled} onClick={() => copy(text)}>
                {ack === 'copied' ? <Check className="size-4" aria-hidden /> : <Copy className="size-4" aria-hidden />}
                {ack === 'copied' ? t('Copied') : ack === 'failed' ? t('Could not copy') : (label ?? t('Copy the request for the AI'))}
            </Button>
            {label === undefined && (
                <details className="text-sm text-muted-foreground">
                    <summary className="cursor-pointer py-1">{t('See what is copied')}</summary>
                    <pre className="mt-2 max-h-72 overflow-auto rounded-field border border-border bg-muted p-3 text-xs whitespace-pre-wrap">{text}</pre>
                </details>
            )}
        </div>
    );
}
