import { Link, router, usePage } from '@inertiajs/react';
import { Download, Ellipsis, Pencil } from 'lucide-react';
import { useRef, useState } from 'react';
import { csrfToken } from '@/admin/admin-layout';
import { afterProof } from '@/admin/after-proof';
import { BulkEditDialog } from '@/admin/components/bulk-edit-dialog';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { ProfileFormField } from '@/pages/member/types';

/** App\Admin\Members\MemberOperation */
type Operation = 'grant-administrator' | 'revoke-administrator' | 'reject-login' | 'allow-login' | 'let-propose' | 'stop-proposing' | 'let-propose-settings' | 'stop-proposing-settings' | 'remove-second-factor' | 'disconnect-accounts' | 'withdraw';

interface MemberRow {
    id: number;
    name: string;
    email: string | null;
    loginId: string | null;
    isMailed: boolean;
    isAdministrator: boolean;
    isLoginRejected: boolean;
    /** Null for a person. */
    aiOwner: string | null;
    /** An AI account that may propose to the administrators. */
    proposes: boolean;
    proposesSettings: boolean;
    hasTwoFactor: boolean;
    createdAt: string | null;
    lastLoginAt: string | null;
    inviter: string | null;
    /** On the member pages; null where the member blocks this administrator, whom that page then refuses. */
    profileUrl: string | null;
    /** What the member wrote, in the panel. */
    postsUrl: string;
    /** Null while the site does not let administrators edit what members entered. */
    editUrl: string | null;
    operations: Operation[];
}

/** App\Admin\Members\MemberListScreen::toProps() */
interface Props extends ScreenProps {
    list: ListProps<MemberRow>;
    /** The items one value can be given to several members in. */
    sameValueFields: ProfileFormField[];
    export: { url: string; maxSelected: number };
}

const NEEDS_PROOF: Operation[] = ['grant-administrator', 'remove-second-factor', 'disconnect-accounts'];

export default function MembersPage({ title, note, links, list, sameValueFields, export: exporter }: Props) {
    const t = useT();
    const [exporting, setExporting] = useState<number[] | 'all' | null>(null);
    const [editing, setEditing] = useState<number[] | null>(null);
    const openExport = (which: number[] | 'all') => afterProof(() => setExporting(which));

    const columns: Column<MemberRow>[] = [
        { key: 'id', label: 'ID', sortable: true, cell: (row) => row.id },
        { key: 'name', label: t('Name'), sortable: true, isName: true, phone: 'title', cell: (row) => row.name },
        { key: 'email', label: t('Email or login ID'), phone: 'plain', cell: (row) => row.email ?? row.loginId },
        { key: 'state', label: t('Status'), phone: 'plain', cell: (row) => <States row={row} /> },
        { key: 'created_at', label: t('Registered at'), sortable: true, nowrap: true, cell: (row) => row.createdAt },
        { key: 'last_login_at', label: t('Last login'), sortable: true, nowrap: true, cell: (row) => row.lastLoginAt },
        { key: 'inviter', label: t('Invited by'), optional: true, isName: true, cell: (row) => row.inviter },
    ];

    return (
        <>
            <ScreenHead title={title} note={note} links={links}>
                <Button variant="outline" size="sm" onClick={() => openExport('all')}>
                    <Download className="size-4" aria-hidden />
                    {t('Export as CSV')}
                </Button>
            </ScreenHead>
            <DataList
                name="members"
                title={title}
                list={list}
                columns={columns}
                searchLabel={t('ID, name or email address')}
                rowLabel={(row) => row.name}
                rowActions={(row) => <RowMenu row={row} />}
                maxChosen={exporter.maxSelected}
                bulkActions={(ids) => (
                    <>
                        {sameValueFields.length > 0 && (
                            <Button variant="secondary" size="sm" onClick={() => setEditing(ids)}>
                                <Pencil className="size-4" aria-hidden />
                                {t('Change an item of the selected members')}
                            </Button>
                        )}
                        <Button variant="secondary" size="sm" onClick={() => openExport(ids)}>
                            <Download className="size-4" aria-hidden />
                            {t('Export selected members as CSV')}
                        </Button>
                    </>
                )}
            />
            {editing !== null && sameValueFields.length > 0 && <BulkEditDialog ids={editing} fields={sameValueFields} onClose={() => setEditing(null)} />}
            <ExportDialog which={exporting} url={exporter.url} onClose={() => setExporting(null)} />
        </>
    );
}

function States({ row }: { row: MemberRow }) {
    const t = useT();
    const states = [
        row.isAdministrator && { label: t('Administrator'), className: 'bg-primary/15' },
        row.aiOwner !== null && { label: t('AI account'), className: 'bg-muted' },
        row.proposes && { label: t('Proposes about posts and logins'), className: 'bg-primary/15' },
        row.proposesSettings && { label: t('Proposes changes of settings'), className: 'bg-primary/15' },
        row.isLoginRejected && { label: t('Login rejected'), className: 'bg-destructive/15' },
        row.hasTwoFactor && { label: t('Two-factor authentication'), className: 'bg-success/15' },
    ].filter((state) => state !== false);

    return states.length === 0 ? null : (
        <span className="flex flex-wrap gap-1">
            {states.map((state) => (
                <span key={state.label} className={`rounded-full px-2 whitespace-nowrap py-0.5 text-xs text-foreground ${state.className}`}>
                    {state.label}
                </span>
            ))}
            {row.aiOwner !== null && <span className="w-full max-w-28 break-keep wrap-break-word text-xs text-muted-foreground">{t('Owner: :name', { name: row.aiOwner })}</span>}
        </span>
    );
}

function RowMenu({ row }: { row: MemberRow }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);
    const copy = useOperationCopy(row);

    const run = async (operation: Operation) => {
        const { label, description, danger, confirmLabel = label } = copy[operation];
        if (await confirm({ title: `${label}: ${row.name}`, description, confirmLabel, danger, whole: true, opener: trigger.current })) {
            router.post(`/admin/members/${row.id}/${operation}`, {}, { preserveScroll: true });
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button ref={trigger} variant="ghost" size="icon" aria-label={t('Operations on :name', { name: row.name })}>
                    <Ellipsis className="size-5" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {row.profileUrl !== null && (
                    <DropdownMenuItem asChild>
                        <a href={row.profileUrl}>{t('Open the profile')}</a>
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem asChild>
                    <Link href={row.postsUrl}>{t('See what they wrote')}</Link>
                </DropdownMenuItem>
                {row.editUrl !== null && (
                    <DropdownMenuItem asChild>
                        <Link href={row.editUrl + window.location.search}>{t('Edit what they entered')}</Link>
                    </DropdownMenuItem>
                )}
                {row.operations.length > 0 && <DropdownMenuSeparator />}
                {row.operations.map((operation) => (
                    <DropdownMenuItem
                        key={operation}
                        variant={copy[operation].danger ? 'destructive' : 'default'}
                        onSelect={() => (NEEDS_PROOF.includes(operation) ? afterProof(() => void run(operation)) : void run(operation))}
                    >
                        {copy[operation].label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function useOperationCopy(row: MemberRow): Record<Operation, { label: string; description: string; danger: boolean; confirmLabel?: string }> {
    const t = useT();
    const { externalOnly } = usePage<PageProps>().props;
    const { name } = row;

    return {
        'grant-administrator': {
            label: t('Make administrator'),
            description: t(':name will be able to open this admin panel with their member account.', { name }),
            danger: false,
        },
        'revoke-administrator': {
            label: t('Remove administrator role'),
            description: t(':name will no longer be able to open this admin panel. Their member account stays as it is.', { name }),
            danger: true,
        },
        'reject-login': { label: t('Reject login'), description: t('The member is signed out everywhere and cannot log in until an administrator allows it again. The posts stay.'), danger: true },
        'allow-login': {
            label: t('Allow login'),
            description: [
                t('The member will be able to log in again.'),
                row.aiOwner === null &&
                    (externalOnly
                        ? t('If somebody else got into the account, have the member secure the account they sign in with first.')
                        : row.isMailed
                          ? t(
                                'The password is still the one from before. If somebody else got into the account, first make sure that the email address is the member\'s own, and have the member set a new password by the reset mail from the login page.',
                            )
                          : t('The password is still the one from before. If somebody else got into the account, have the member set a new one right away.')),
                row.aiOwner === null && row.hasTwoFactor && t('The two-factor authentication is as it was too, passkeys included. In that case remove it before you allow the login.'),
            ]
                .filter((line) => line !== false)
                .join('\n'),
            danger: false,
        },
        'let-propose': {
            label: t('Let it propose about posts and logins'),
            description: t(
                'This AI account can then propose deleting a post it can read, or stopping a login. Nothing happens until an administrator approves it under “Proposals by AI”. What it reads stays as it is now.',
            ),
            danger: false,
            confirmLabel: t('Allow this'),
        },
        'stop-proposing': {
            label: t('Stop it proposing about posts and logins'),
            description: t('What it has proposed already stays until an administrator answers it.'),
            danger: false,
        },
        'let-propose-settings': {
            label: t('Let it propose changes of the settings'),
            description: t(
                'This AI account can then read the settings of the site, except those of security, AI, design, HTML and limits, and propose changes of them. Nothing changes until an administrator approves it under “Proposals by AI”.',
            ),
            danger: false,
            confirmLabel: t('Allow this'),
        },
        'stop-proposing-settings': {
            label: t('Stop it proposing changes of the settings'),
            description: t('What it has proposed already stays until an administrator answers it.'),
            danger: false,
        },
        'remove-second-factor': {
            label: t('Remove two-factor authentication'),
            description: [
                externalOnly
                    ? t(
                          "Confirm that the request comes from :name before you remove it. This removes the member's two-factor authentication entirely, recovery codes included, and the member then signs in with their external account alone.",
                          { name },
                      )
                    : t(
                          "Confirm that the request comes from :name before you remove it. This removes the member's two-factor authentication entirely, recovery codes included, and the member then signs in with their password, or with an external account they have connected, alone. One who has neither has to set a password first, as after forgetting one.",
                          { name },
                      ),
                t('Anyone signed in as the member is signed out.'),
                row.isMailed ? t('The member is told by email.') : t('No mail reaches the member, so a notification on the site tells them.'),
            ].join('\n'),
            danger: true,
        },
        'disconnect-accounts': {
            label: t('Disconnect external accounts'),
            description: [
                t('For a member whose account at the company or the service was made anew. The next sign-in with an account that has the email address of :name connects that one.', { name }),
                t('Anyone signed in as the member is signed out.'),
            ].join('\n'),
            danger: true,
        },
        withdraw: {
            label: t('Withdraw this member'),
            description: t('Their posts and everything else of theirs are deleted. This cannot be undone.'),
            danger: true,
        },
    };
}

/** A form the browser itself sends, since the answer is the file. */
function ExportDialog({ which, url, onClose }: { which: number[] | 'all' | null; url: string; onClose: () => void }) {
    const t = useT();
    const [scope, setScope] = useState<'all' | 'range'>('all');

    return (
        <Dialog open={which !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent closeLabel={t('Close')}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8">
                        {which === 'all' ? t('Export members as CSV') : t('Export the selected members as CSV')}
                    </Heading>
                </DialogTitle>
                <DialogDescription asChild>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {which === 'all'
                            ? t(
                                  'Each member with their email address and every profile item, including items they show to no one. The search and filters of the list do not apply.',
                              )
                            : t('Each member with their email address and every profile item, including items they show to no one.')}
                    </p>
                </DialogDescription>
                <form method="post" action={url} className="mt-4 space-y-4 text-sm" onSubmit={() => setTimeout(onClose, 0)}>
                    <input type="hidden" name="_token" value={csrfToken()} />
                    <input type="hidden" name="scope" value={which === 'all' ? scope : 'selected'} />
                    {Array.isArray(which) && <input type="hidden" name="ids" value={which.join(',')} />}
                    {which === 'all' && (
                        <fieldset className="space-y-2">
                            <legend className="sr-only">{t('Members to export')}</legend>
                            <label className="flex min-h-11 items-center gap-3">
                                <input type="radio" className="size-4 accent-selected" checked={scope === 'all'} onChange={() => setScope('all')} />
                                {t('All members')}
                            </label>
                            <label className="flex min-h-11 items-center gap-3">
                                <input
                                    type="radio"
                                    className="size-4 accent-selected"
                                    checked={scope === 'range'}
                                    onChange={() => setScope('range')}
                                />
                                {t('Members by ID range')}
                            </label>
                            {scope === 'range' && (
                                <div className="grid grid-cols-2 gap-3 pl-7">
                                    <Input type="number" name="from" min={1} aria-label={t('From ID')} placeholder={t('From ID')} />
                                    <Input type="number" name="to" min={1} aria-label={t('To ID')} placeholder={t('To ID')} />
                                </div>
                            )}
                        </fieldset>
                    )}
                    <Button type="submit">
                        <Download className="size-4" aria-hidden />
                        {t('Download CSV')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
