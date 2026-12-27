import { router, useForm } from '@inertiajs/react';
import { CircleX, TriangleAlert } from 'lucide-react';
import { useRef } from 'react';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useSaveKey } from '@/admin/use-save-key';
import { useConfirm, type ConfirmOptions } from '@/components/confirm-dialog';
import { Button, buttonVariants } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

interface PendingLink {
    id: number;
    email: string;
    source: string;
    byMember: boolean;
    inviter: string | null;
    createdAt: string | null;
    expiresAt: string | null;
}

interface InviteLink {
    id: number;
    member: string;
    uses: number;
    maxUses: number | null;
    createdAt: string | null;
    expiresAt: string;
}

/** App\Admin\Members\InviteMembers::toProps() */
interface Props extends ScreenProps {
    /** Whether the site sends mail; without it an administrator makes a link on the members' side. */
    mail: boolean;
    inviteUrl: string;
    full: boolean;
    /** False where the server only writes mail to a log. */
    mailIsSent: boolean;
    /** How long a mailed link works. */
    linkHours: number;
    list: ListProps<PendingLink>;
    maxSelected: number;
    inviteLinks: InviteLink[];
    /** The lines of the last send that were not mailed and can be put right. */
    unsent: string[];
}

export default function InviteMembersPage({ title, url, note, links, mail, inviteUrl, full, mailIsSent, linkHours, list, maxSelected, inviteLinks, unsent }: Props) {
    const t = useT();

    return (
        <>
            <ScreenHead title={title} note={note} links={links} />
            {!mailIsSent && (
                <p className="flex items-start gap-3 rounded-card border border-warning/40 bg-warning/10 px-4 py-3 text-sm">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                    {t('This site does not send mail yet, so invitations reach nobody. Ask whoever runs the server to set up the sending of mail.')}
                </p>
            )}
            {/* The list stays when no one can be invited: revoking a link is one way to free a seat. */}
            {mail ? <InviteForm url={url} full={full} linkHours={linkHours} unsent={unsent} /> : <InviteByLink inviteUrl={inviteUrl} full={full} />}
            {(mail || list.meta.total > 0) && <PendingLinks url={url} list={list} maxSelected={maxSelected} />}
            {inviteLinks.length > 0 && <InviteLinks url={url} links={inviteLinks} />}
        </>
    );
}

function InviteByLink({ inviteUrl, full }: { inviteUrl: string; full: boolean }) {
    const t = useT();
    return (
        <Panel>
            <div className="max-w-3xl space-y-4 text-sm">
                {full ? <NoSeatLeft /> : <p>{t('This site sends no mail. Make an invite link and hand it to the person.')}</p>}
                {!full && (
                    <a href={inviteUrl} className={buttonVariants()}>
                        {t('Make an invite link')}
                    </a>
                )}
            </div>
        </Panel>
    );
}

function NoSeatLeft() {
    const t = useT();

    return (
        <div className="space-y-2 text-sm">
            <p>{t('The site is at its member capacity, so no one can be invited.')}</p>
            <p>{t('To invite someone, remove a member, revoke a pending link below or raise the member capacity.')}</p>
        </div>
    );
}

/** What is in the box stays while no one can be invited, for when a seat is free again. */
function InviteForm({ url, full, linkHours, unsent }: { url: string; full: boolean; linkHours: number; unsent: string[] }) {
    const t = useT();
    const form = useForm({ emails: unsent.join('\n') });
    const formRef = useRef<HTMLFormElement>(null);
    useUnsavedGuard(form.data.emails.trim() !== '');
    useSaveKey(formRef);

    return (
        <Panel>
            <form
                ref={formRef}
                noValidate
                className="max-w-3xl space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!form.processing && !full) {
                        form.post(url, {
                            preserveScroll: 'errors',
                            onSuccess: ({ props }) => form.setData({ emails: (props as unknown as Props).unsent.join('\n') }),
                        });
                    }
                }}
            >
                {full && <NoSeatLeft />}
                {(!full || form.data.emails !== '') && (
                    <Field
                        label={t('Email addresses')}
                        help={[
                            t('Enter one email address per line, or paste a list from a mail program. Each address receives a registration link.'),
                            // Hours alone: a site that sets minutes knows what it set.
                            ...(Number.isInteger(linkHours) ? [linkHours === 1 ? t('The link works for 1 hour.') : t('The link works for :hours hours.', { hours: linkHours })] : []),
                        ].join(' ')}
                        error={form.errors.emails}
                        required
                    >
                        <Textarea
                            rows={6}
                            inputMode="email"
                            autoCapitalize="none"
                            spellCheck={false}
                            value={form.data.emails}
                            onChange={(event) => form.setData('emails', event.target.value)}
                        />
                    </Field>
                )}
                {!full && (
                    <Button type="submit" loading={form.processing}>
                        {t('Send invitations')}
                    </Button>
                )}
            </form>
        </Panel>
    );
}

function PendingLinks({ url, list, maxSelected }: { url: string; list: ListProps<PendingLink>; maxSelected: number }) {
    const t = useT();
    const confirm = useConfirm();
    const columns: Column<PendingLink>[] = [
        { key: 'email', label: t('Email address'), phone: 'title', cell: (row) => <span className="wrap-anywhere">{row.email}</span> },
        { key: 'source', label: t('Type'), nowrap: true, cell: (row) => row.source },
        { key: 'inviter', label: t('Invited by'), isName: true, cell: (row) => row.inviter },
        { key: 'created_at', label: t('Issued at'), sortable: true, nowrap: true, cell: (row) => row.createdAt },
        { key: 'expires_at', label: t('Expires at'), nowrap: true, cell: (row) => row.expiresAt },
    ];

    const revoke = async (ids: number[], question: ConfirmOptions, before?: () => void) => {
        if (await confirm({ ...question, danger: true, whole: true })) {
            before?.();
            router.post(`${url}/revoke`, { ids }, { preserveScroll: true, preserveState: true });
        }
    };

    return (
        <section className="space-y-3">
            <div className="space-y-1">
                <Heading as="h2" variant="section">
                    {t('Pending registration links')}
                </Heading>
                <p className="text-sm text-muted-foreground">
                    {t('Invitations and sign-up requests whose link has not been used yet. Each link works until it is used, expires or is revoked.')}
                </p>
            </div>
            {list.meta.total === 0 && list.state.q === '' ? (
                <Panel>
                    <p className="text-sm text-muted-foreground">{t('No pending links')}</p>
                </Panel>
            ) : (
                <DataList
                    name="pending-links"
                    title={t('Pending registration links')}
                    list={list}
                    columns={columns}
                    searchLabel={t('Email address')}
                    rowLabel={(row) => row.email}
                    rowActions={(row) => (
                        <EndButton
                            label={t('Revoke link')}
                            of={row.email}
                            onClick={() =>
                                void revoke([row.id], {
                                    title: t('Revoke this link?'),
                                    description: [
                                        t(
                                            ':email can no longer register with this link, nor with one reissued on this row since this list was shown. They are not told.',
                                            { email: row.email },
                                        ),
                                        ...(row.byMember
                                            ? [
                                                  t(
                                                      'If you invite the address again yourself, registering will not make them a %friend% of the member who invited them.',
                                                  ),
                                              ]
                                            : []),
                                    ].join('\n'),
                                    confirmLabel: t('Revoke link'),
                                })
                            }
                        />
                    )}
                    maxChosen={maxSelected}
                    bulkActions={(ids, clear) => (
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() =>
                                void revoke(
                                    ids,
                                    {
                                        title: t('Revoke the selected links?'),
                                        description: t(
                                            'The selected links stop working, as does a link reissued on the same row since this list was shown, unless it became an administrator role invite. The people they were sent to are not told.',
                                        ),
                                        confirmLabel: t('Revoke selected links'),
                                    },
                                    clear,
                                )
                            }
                        >
                            {t('Revoke selected links')}
                        </Button>
                    )}
                />
            )}
        </section>
    );
}

function InviteLinks({ url, links }: { url: string; links: InviteLink[] }) {
    const t = useT();
    const confirm = useConfirm();

    const stop = async (link: InviteLink) => {
        const sure = await confirm({
            title: t('Stop this invite link?'),
            description: t('No one can register with it any more, including people who have already been mailed.'),
            confirmLabel: t('Stop link'),
            danger: true,
            whole: true,
        });
        if (sure) {
            router.post(`${url}/links/${link.id}/stop`, {}, { preserveScroll: true, preserveState: true });
        }
    };

    return (
        <section className="space-y-3">
            <div className="space-y-1">
                <Heading as="h2" variant="section">
                    {t('Invite links')}
                </Heading>
                <p className="text-sm text-muted-foreground">{t('Invite links members have made that still work.')}</p>
            </div>
            <Panel flush>
                <ul className="divide-y divide-border">
                    {links.map((link) => (
                        <li key={link.id} className="flex items-center gap-3 px-4 py-3 text-sm">
                            <div className="flex min-w-0 flex-1 flex-wrap gap-x-6 gap-y-1">
                                <span className="min-w-0 flex-[1_1_100%] wrap-anywhere">{link.member}</span>
                                <span className="text-muted-foreground">
                                    {t('Registered')}: {link.uses} / {link.maxUses ?? t('No limit')}
                                </span>
                                <span className="text-muted-foreground">
                                    {t('Issued at')}: {link.createdAt}
                                </span>
                                <span className="text-muted-foreground">
                                    {t('Expires at')}: {link.expiresAt}
                                </span>
                            </div>
                            <EndButton label={t('Stop link')} of={link.member} onClick={() => void stop(link)} />
                        </li>
                    ))}
                </ul>
            </Panel>
        </section>
    );
}

/** What ends one link, at the end of its row. */
function EndButton({ label, of, onClick }: { label: string; of: string; onClick: () => void }) {
    return (
        <Button variant="ghost" size="sm" className="shrink-0" aria-label={`${label}: ${of}`} onClick={onClick}>
            <CircleX className="size-4" aria-hidden />
            <span className="max-sm:hidden whitespace-nowrap">{label}</span>
        </Button>
    );
}
