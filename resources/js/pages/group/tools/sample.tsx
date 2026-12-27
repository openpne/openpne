import { Head, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import { Card } from '@/components/card';
import { Button } from '@/components/ui/button';
import { Field, FormActions } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import type { CommunitySummary } from '@/pages/community/types';
import type { PageProps } from '@/types';
import { exampleRecords } from './example';
import { tryingStore } from './store';
import { type Person, ToolFrame } from './tool-frame';

interface SampleProps extends PageProps {
    group: CommunitySummary;
    sample: { key: string; name: string; summary: string; html: string; people: string[]; records: unknown[] };
    me: Person;
}

export default function SampleTool() {
    const t = useT();
    const { group, sample, me } = usePage<SampleProps>().props;
    const form = useForm({ name: sample.name, html: sample.html, sample: sample.key });
    const [{ store, people }] = useState(() => {
        // Nobody of the group: what is made up would read as theirs.
        const made = [me, ...sample.people.map((name, i) => ({ id: -1 - i, name }))];

        return { people: made, store: tryingStore(me, () => Promise.resolve(exampleRecords(sample.records, made, new Date()))) };
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/groups/${group.id}/tools`);
    };

    return (
        <>
            <Head title={`${sample.name} - ${group.name}`} />
            <Heading variant="page">{sample.name}</Heading>
            <p className="px-1 text-sm text-muted-foreground">{sample.summary}</p>
            <Card>
                <p className="border-b border-border bg-muted px-4 py-2.5 text-sm text-muted-foreground">{t('An example to try. Nothing here is kept, and it starts empty once added.')}</p>
                <ToolFrame name={sample.name} html={sample.html} store={store} me={me} people={people} />
            </Card>
            <form onSubmit={submit} className="space-y-4">
                <Field label={t('Name')} help={t('For example: say what it is for, when there may be more than one.')} error={form.errors.name ?? form.errors.html}>
                    <Input value={form.data.name} maxLength={100} required onChange={(event) => form.setData('name', event.target.value)} />
                </Field>
                <FormActions>
                    <Button type="submit" loading={form.processing}>
                        {t('Add it to :name', { name: group.name })}
                    </Button>
                </FormActions>
            </form>
        </>
    );
}
