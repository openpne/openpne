import { Head, router } from '@inertiajs/react';
import { Download, Ellipsis } from 'lucide-react';
import { useRef, useState } from 'react';
import { csrfToken } from '@/admin/admin-layout';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';

/** App\Admin\Members\MemberOperation */
type Operation = 'grant-administrator' | 'revoke-administrator' | 'reject-login' | 'allow-login' | 'remove-second-factor' | 'withdraw';

interface MemberRow {
    id: number;
    name: string;
    email: string | null;
    isAdministrator: boolean;
    isLoginRejected: boolean;
    hasTwoFactor: boolean;
    createdAt: string | null;
    lastLoginAt: string | null;
    inviter: string | null;
    operations: Operation[];
}

interface Props {
    list: ListProps<MemberRow>;
    provenRecently: boolean;
    exportUrl: string;
}

const NEEDS_PROOF: Operation[] = ['grant-administrator', 'remove-second-factor'];

/** Asks who the administrator is once more, and comes back here; the server asks again whatever this page says. */
const prove = () => router.post('/admin/next/proof');

export default function MembersPage({ list, provenRecently, exportUrl }: Props) {
    const t = useT();
    const date = useDateFormat();
    const [exporting, setExporting] = useState<number[] | 'all' | null>(null);
    const openExport = (which: number[] | 'all') => (provenRecently ? setExporting(which) : prove());

    const columns: Column<MemberRow>[] = [
        { key: 'id', label: 'ID', sortable: true, cell: (row) => row.id },
        { key: 'name', label: t('Name'), sortable: true, phone: 'title', cell: (row) => row.name },
        { key: 'email', label: t('Email'), phone: 'plain', cell: (row) => row.email },
        { key: 'state', label: t('Status'), phone: 'plain', cell: (row) => <States row={row} /> },
        { key: 'created_at', label: t('Created At'), sortable: true, cell: (row) => row.createdAt && date.listStamp(row.createdAt) },
        { key: 'last_login_at', label: t('Last login'), sortable: true, cell: (row) => row.lastLoginAt && date.listStamp(row.lastLoginAt) },
        { key: 'inviter', label: t('Invited by'), optional: true, cell: (row) => row.inviter },
    ];

    return (
        <>
            <Head title={t('Member list')} />
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Heading>{t('Member list')}</Heading>
                <Button variant="outline" size="sm" onClick={() => openExport('all')}>
                    <Download className="size-4" aria-hidden />
                    {t('Export as CSV')}
                </Button>
            </div>
            <DataList
                name="members"
                list={list}
                columns={columns}
                searchLabel={t('ID, name or email address')}
                rowLabel={(row) => row.name}
                rowActions={(row) => <RowMenu row={row} provenRecently={provenRecently} />}
                bulkActions={(ids) => (
                    <Button variant="secondary" size="sm" onClick={() => openExport(ids)}>
                        <Download className="size-4" aria-hidden />
                        {t('Export selected members as CSV')}
                    </Button>
                )}
            />
            <ExportDialog which={exporting} url={exportUrl} onClose={() => setExporting(null)} />
        </>
    );
}

function States({ row }: { row: MemberRow }) {
    const t = useT();
    const states = [
        row.isAdministrator && { label: t('Administrator'), className: 'bg-primary/15' },
        row.isLoginRejected && { label: t('Login rejected'), className: 'bg-destructive/15' },
        row.hasTwoFactor && { label: t('Two-factor authentication'), className: 'bg-success/15' },
    ].filter((state) => state !== false);

    return states.length === 0 ? null : (
        <span className="flex flex-wrap gap-1">
            {states.map((state) => (
                <span key={state.label} className={`rounded-full px-2 py-0.5 text-xs text-foreground ${state.className}`}>
                    {state.label}
                </span>
            ))}
        </span>
    );
}

function RowMenu({ row, provenRecently }: { row: MemberRow; provenRecently: boolean }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);
    const copy = useOperationCopy(row);

    if (row.operations.length === 0) {
        return null;
    }

    const run = async (operation: Operation) => {
        if (NEEDS_PROOF.includes(operation) && !provenRecently) {
            prove();
            return;
        }
        const { label, description, danger } = copy[operation];
        if (await confirm({ title: `${label}: ${row.name}`, description, confirmLabel: label, danger, whole: true, opener: trigger.current })) {
            router.post(`/admin/next/members/${row.id}/${operation}`, {}, { preserveScroll: true });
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
                {row.operations.map((operation) => (
                    <DropdownMenuItem key={operation} variant={copy[operation].danger ? 'destructive' : 'default'} onSelect={() => void run(operation)}>
                        {copy[operation].label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function useOperationCopy(row: MemberRow): Record<Operation, { label: string; description: string; danger: boolean }> {
    const t = useT();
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
        'reject-login': { label: t('Reject login'), description: t('Anyone signed in as the member is signed out.'), danger: true },
        'allow-login': { label: t('Allow login'), description: t('The member will be able to log in again.'), danger: false },
        'remove-second-factor': {
            label: t('Remove two-factor authentication'),
            description: [
                t(
                    "Confirm that the request comes from :name before you remove it. This removes the member's two-factor authentication entirely, recovery codes included, and the member then signs in with their password alone.",
                    { name },
                ),
                t('Anyone signed in as the member is signed out.'),
                row.email ? t('The member is told by email.') : t('The member has no email address, so no email tells them.'),
            ].join('\n'),
            danger: true,
        },
        withdraw: { label: t('Withdraw this member'), description: t('Their posts and everything else of theirs are deleted. This cannot be undone.'), danger: true },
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
                        {t('Each member with their email address and every profile item, including items they show to no one.')}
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
                                <input type="radio" className="size-4 accent-selected" checked={scope === 'range'} onChange={() => setScope('range')} />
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
