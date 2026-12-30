import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import type { PageProps } from '@/types';
import type { FriendMember } from './types';

interface LinkProps extends PageProps {
    target: FriendMember;
}

export default function FriendLink() {
    const t = useT();
    const { target } = usePage<LinkProps>().props;
    const begun = { target_id: target.id, note: '' };
    const form = useForm(begun);
    useUnsavedGuard(form.isDirty);
    useKeptWriting(`/friend/link?id=${target.id}`, begun, form.data, form.isDirty, form.setData, 'new');

    function submit() {
        form.post('/friend/link', { preserveState: true });
    }

    const title = t('Send a %friend% request');

    return (
        <>
            <Head title={title} />
            <Heading variant="page">{title}</Heading>

            <Panel bodyClassName="space-y-4">
                <p className="text-foreground">{t('Send a %friend% request to :name?', { name: target.name })}</p>

                <Field label={t('Short note (optional)')} htmlFor="friend_link_note" error={form.errors.note}>
                    <Textarea rows={4} value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
                </Field>

                <div className="flex items-center gap-3">
                    <Button type="button" onClick={submit} loading={form.processing}>
                        {t('Send request')}
                    </Button>
                    <Link href="/friend/list" className="text-sm text-link hover:underline">
                        {t('Cancel')}
                    </Link>
                </div>
            </Panel>
        </>
    );
}
