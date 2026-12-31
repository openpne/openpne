import { Head, Link, router, usePage } from '@inertiajs/react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { Pagination } from '@/components/pagination';
import { RequestNoteText } from '@/components/request-note-text';
import { Button } from '@/components/ui/button';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import type { FriendMember, PaginatedFriends, PaginatedReceivedRequests } from './types';

interface ManageProps extends PageProps {
    received: PaginatedReceivedRequests;
    sent: PaginatedFriends;
}

function MemberCell({ member }: { member: FriendMember }) {
    return (
        <div className="flex min-w-0 max-w-max grow basis-34 items-center gap-2">
            <Link href={`/member/${member.id}`} className="flex min-w-0 items-center gap-3 text-foreground hover:underline">
                <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size="md" decorative />
                <span className="min-w-0 truncate">{member.name}</span>
            </Link>
            <AiChip isAi={member.isAi} />
        </div>
    );
}

export default function FriendRequests() {
    const t = useT();
    const { received, sent } = usePage<ManageProps>().props;

    function accept(requesterId: number) {
        router.post('/friend/accept', { requester_id: requesterId });
    }

    function reject(requesterId: number) {
        router.post('/friend/reject', { requester_id: requesterId });
    }

    function cancel(targetId: number) {
        router.post('/friend/cancel', { target_id: targetId });
    }

    const headTitle = t('Pending %friend% requests');

    return (
        <>
            <Head title={headTitle} />
            <div className="space-y-4">
                <section className="space-y-2">
                    <Panel flush title={t('Requests received')}>
                        {received.data.length === 0 ? (
                            <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No pending requests.')}</p>
                        ) : (
                            <List>
                                {received.data.map((requester) => (
                                    <ListRow key={requester.id} className="flex-wrap">
                                        <div className="min-w-0 max-w-max grow basis-34 space-y-1">
                                            <MemberCell member={requester} />
                                            <RequestNoteText note={requester.note} />
                                        </div>
                                        <div className="ml-auto flex max-w-full flex-wrap gap-2 pointer-coarse:gap-5">
                                            <Button type="button" size="sm" className="pointer-coarse:min-h-11 pointer-coarse:min-w-15" onClick={() => accept(requester.id)}>
                                                {t('Accept')}
                                            </Button>
                                            <Button type="button" size="sm" variant="secondary" className="pointer-coarse:min-h-11 pointer-coarse:min-w-15" onClick={() => reject(requester.id)}>
                                                {t('Reject')}
                                            </Button>
                                        </div>
                                    </ListRow>
                                ))}
                            </List>
                        )}
                    </Panel>
                    {received.data.length > 0 && <Pagination meta={received.meta} pageName="received_page" />}
                </section>

                <section className="space-y-2">
                    <Panel flush title={t('Requests sent')}>
                        {sent.data.length === 0 ? (
                            <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No outgoing requests.')}</p>
                        ) : (
                            <List>
                                {sent.data.map((target) => (
                                    <ListRow key={target.id} className="flex-wrap">
                                        <MemberCell member={target} />
                                        <Button type="button" size="sm" variant="secondary" className="ml-auto pointer-coarse:min-h-11" onClick={() => cancel(target.id)}>
                                            {t('Cancel request')}
                                        </Button>
                                    </ListRow>
                                ))}
                            </List>
                        )}
                    </Panel>
                    {sent.data.length > 0 && <Pagination meta={sent.meta} pageName="sent_page" />}
                </section>
            </div>
        </>
    );
}
