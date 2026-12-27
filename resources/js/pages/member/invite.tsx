import { Head, useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { DirectLinkForm, InviteLinkForm, InviteLinkItem, type InviteLink } from '@/components/invite-links';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { RegistrationPaused } from '@/components/registration-paused';
import { useT } from '@/lib/i18n';
import { returnFocus } from '@/lib/return-focus';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

type Props = { paused: boolean; dayOptions: number[]; maxUsesOptions: (number | null)[]; links: InviteLink[]; mail: boolean; withoutEmail: { dayOptions: number[]; maxUsesOptions: number[] } | null };

export default function MemberInvite({ paused, dayOptions, maxUsesOptions, links, mail, withoutEmail }: Props) {
    const t = useT();
    // Flashed after a send: "invitation sent" or "already has an account".
    const { data, setData, post, processing, errors, isDirty } = useForm<Record<string, string>>({
        email: '',
        message: '',
    });
    useUnsavedGuard(isDirty);

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        post('/invite', {
            // On to the next person: the address is typed over, and the message goes to them too.
            onSuccess: () => {
                const email = document.getElementById('email');
                if (email instanceof HTMLInputElement && returnFocus(email)) {
                    email.select();
                }
            },
        });
    }

    const title = t('Invite a new member');
    const linkList = links.some((link) => !link.withoutEmail) && (
        <ul className="space-y-5">
            {links.filter((link) => !link.withoutEmail).map((link) => (
                <InviteLinkItem key={link.id} link={link} />
            ))}
        </ul>
    );

    const registering = links.filter((link) => link.withoutEmail);
    const registeringList = registering.length > 0 && (
        <ul className="space-y-5">
            {registering.map((link) => (
                <InviteLinkItem key={link.id} link={link} />
            ))}
        </ul>
    );

    if (paused) {
        return (
            <>
                <Head title={title} />
                <Heading variant="page">{title}</Heading>
                <Panel>
                    <RegistrationPaused />
                </Panel>
                {registeringList && <Panel title={mail ? t('Invite someone without an email address') : t('Invite link')}>{registeringList}</Panel>}
                {mail && linkList && <Panel title={t('Invite link')}>{linkList}</Panel>}
            </>
        );
    }

    return (
        <>
            <Head title={title} />
            <Heading variant="page">{title}</Heading>

            {withoutEmail && (
                <Panel title={mail ? t('Invite someone without an email address') : t('Invite link')} bodyClassName="space-y-5">
                    <p className="text-sm text-muted-foreground">
                        {mail
                            ? t('Opening the link registers them at once with a login ID and a password, so give it only to that person.')
                            : t('Opening the link registers a person at once with a login ID and a password, so give it only to those you invite.')}
                    </p>
                    {registeringList}
                    <DirectLinkForm {...withoutEmail} />
                </Panel>
            )}

            {mail && <Panel title={t('Invite link')} bodyClassName="space-y-5">
                <p className="text-sm text-muted-foreground">{t('Anyone who has the link can register until it expires or you stop it.')}</p>
                {linkList}
                <InviteLinkForm dayOptions={dayOptions} maxUsesOptions={maxUsesOptions} />
            </Panel>}

            {mail && <Panel title={t('Invite by email')}>
                <form onSubmit={submit} className="space-y-4">
                    <Field label={t('Email')} htmlFor="email" error={errors.email}>
                        <Input
                            id="email"
                            type="email"
                            name="email"
                            autoComplete="off"
                            required
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                        />
                    </Field>

                    <Field label={t('Message (optional)')} htmlFor="message" error={errors.message}>
                        <Textarea
                            id="message"
                            name="message"
                            rows={4}
                            value={data.message}
                            onChange={(e) => setData('message', e.target.value)}
                        />
                    </Field>

                    <Button type="submit" loading={processing} className="w-full">
                        {t('Send invitation')}
                    </Button>
                </form>
            </Panel>}
        </>
    );
}
