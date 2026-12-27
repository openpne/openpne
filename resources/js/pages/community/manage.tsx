import { Head, Link, router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { useConfirm } from '@/components/confirm-dialog';
import { Pagination } from '@/components/pagination';
import { RequestNoteDialog } from '@/components/request-note-dialog';
import { Button } from '@/components/ui/button';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { CommunityMemberRow, CommunityRoleSlug, CommunitySummary, PaginatedCommunityMembers } from './types';

interface ManageProps extends PageProps {
    group: CommunitySummary;
    members: PaginatedCommunityMembers;
    viewerRole: 'admin' | 'sub_admin'; // a plain member cannot reach this screen
    leavingAiAccounts: Record<number, string[]>; // names by the owner's id: they are dropped with the owner
    pendingAdminId: number | null; // a pending transfer nominee cannot be appointed sub-admin
}

function RoleBadge({ role }: { role: CommunityRoleSlug }) {
    const t = useT();
    return (
        <span className="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">
            {role === 'admin' ? t('Admin') : t('Sub-admin')}
        </span>
    );
}

export default function CommunityManage() {
    const t = useT();
    const confirm = useConfirm();
    const { members, group, viewerRole, pendingAdminId, leavingAiAccounts } = usePage<ManageProps>().props;

    const post = (path: 'appoint' | 'demote' | 'drop' | 'transfer' | 'transfer/cancel', memberId: number) =>
        router.post(`/groups/${group.id}/members/${path}`, { member_id: memberId, page: members.meta.currentPage }, { preserveScroll: true });

    const appoint = async (member: CommunityMemberRow) => {
        if (await confirm({ title: t('Make :name a sub-administrator of this %community%?', { name: member.name }), confirmLabel: t('Make sub-admin') })) {
            post('appoint', member.id);
        }
    };
    const demote = async (member: CommunityMemberRow) => {
        if (await confirm({ title: t("Remove :name as this %community%'s sub-administrator?", { name: member.name }), confirmLabel: t('Remove as sub-admin') })) {
            post('demote', member.id);
        }
    };
    const drop = async (member: CommunityMemberRow) => {
        const names = leavingAiAccounts[member.id];
        const description = names ? t('Their AI accounts are dropped too: :names', { names: names.join(t(', ')) }) : undefined;
        if (await confirm({ title: t('Drop :name from this %community%?', { name: member.name }), description, confirmLabel: t('Drop this member'), danger: true })) {
            post('drop', member.id);
        }
    };
    const [nominee, setNominee] = useState<CommunityMemberRow | null>(null);
    const pending = useRef<HTMLSpanElement>(null);

    return (
        <>
            <Head title={`${t('Manage members')} - ${group.name}`} />
            <Panel flush>
                <List>
                    {members.data.map((member) => {
                        const isMember = member.role === 'member';
                        // flex-wrap + a wide identity basis: on narrow screens the action buttons
                        // wrap to their own line instead of squeezing the name to a single glyph.
                        return (
                            <ListRow key={member.id} className="flex-wrap">
                                <div className="flex min-w-0 flex-1 basis-40 items-center gap-3">
                                    <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size="md" decorative />
                                    <Link href={`/member/${member.id}`} className="min-w-0 truncate text-link hover:underline">
                                        {member.name}
                                    </Link>
                                    <AiChip isAi={member.isAi} />
                                </div>
                                {/* The badge rides with the buttons so the identity box is name-only —
                                    otherwise a badge eats the name's width on narrow screens. */}
                                <div className="flex max-w-full shrink-0 flex-wrap items-center gap-2">
                                    {!isMember && <RoleBadge role={member.role} />}
                                    {isMember && (
                                        <Button type="button" size="sm" variant="secondary" onClick={() => drop(member)}>
                                            {t('Drop this member')}
                                        </Button>
                                    )}
                                    {viewerRole === 'admin' && isMember && member.id !== pendingAdminId && (
                                        <Button type="button" size="sm" variant="secondary" onClick={() => appoint(member)}>
                                            {t('Make sub-admin')}
                                        </Button>
                                    )}
                                    {viewerRole === 'admin' && member.role === 'sub_admin' && (
                                        <Button type="button" size="sm" variant="secondary" onClick={() => demote(member)}>
                                            {t('Remove as sub-admin')}
                                        </Button>
                                    )}
                                    {viewerRole === 'admin' && member.id === pendingAdminId && (
                                        <>
                                            <span ref={pending} tabIndex={-1} className="shrink-0 text-xs text-muted-foreground outline-none">{t('Transfer pending')}</span>
                                            <Button type="button" size="sm" variant="secondary" onClick={() => post('transfer/cancel', member.id)}>
                                                {t('Cancel transfer request')}
                                            </Button>
                                        </>
                                    )}
                                    {viewerRole === 'admin' && member.role !== 'admin' && member.id !== pendingAdminId && (
                                        <Button type="button" size="sm" variant="secondary" onClick={() => setNominee(member)}>
                                            {t('Transfer admin role')}
                                        </Button>
                                    )}
                                </div>
                            </ListRow>
                        );
                    })}
                </List>
            </Panel>
            <Pagination meta={members.meta} />
            <RequestNoteDialog
                key={nominee?.id}
                open={nominee !== null}
                onOpenChange={(open) => !open && setNominee(null)}
                title={nominee ? t("Ask :name to take over this %community%'s administration?", { name: nominee.name }) : ''}
                submitLabel={t('Transfer admin role')}
                url={`/groups/${group.id}/members/transfer`}
                data={nominee ? { member_id: nominee.id, page: members.meta.currentPage } : {}}
                focusAfter={pending}
            />
        </>
    );
}
