import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AiChip } from '@/components/ai-chip';
import { Avatar } from '@/components/avatar';
import { Spinner } from '@/components/spinner';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import type { PollData } from '@/lib/polls/types';
import type { MemberRef } from '@/pages/community/types';

interface Voters {
    id: number;
    label: string;
    members: MemberRef[];
}

export function VotersDialog({ poll, onClose }: { poll: PollData; onClose: () => void }) {
    const t = useT();
    const [options, setOptions] = useState<Voters[] | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();

        fetch(`/polls/${poll.id}/voters`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then((response) => (response.ok ? (response.json() as Promise<{ options: Voters[] }>) : Promise.reject(new Error(String(response.status)))))
            .then((payload) => setOptions(payload.options))
            .catch(() => setFailed(!controller.signal.aborted));

        return () => controller.abort();
    }, [poll.id]);

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent closeLabel={t('Close')} aria-describedby={undefined} className="max-h-[70vh] overflow-y-auto">
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8 break-words">
                        {poll.question}
                    </Heading>
                </DialogTitle>
                {failed ? (
                    <p role="alert" className="py-4 text-sm text-destructive">
                        {t('Could not load. Try again.')}
                    </p>
                ) : options === null ? (
                    <p className="flex justify-center py-6 text-muted-foreground">
                        <Spinner size={6} />
                    </p>
                ) : (
                    <div className="mt-3 space-y-4">
                        {options.map((option) => {
                            const count = Math.max(option.members.length, poll.options.find((choice) => choice.id === option.id)?.count ?? 0);

                            return (
                                <section key={option.id}>
                                    <p className="flex gap-2 text-sm text-muted-foreground">
                                        <span className="min-w-0 break-words">{option.label}</span>
                                        <span className="ml-auto shrink-0 tabular-nums">{count === 1 ? t('1 person') : t(':count people', { count })}</span>
                                    </p>
                                    <ul className="mt-1 space-y-1">
                                        {option.members.map((member) => (
                                            <li key={member.id} className="flex items-center gap-2">
                                                <Avatar id={member.id} name={member.name} src={member.imageUrl} color={member.avatarColor} isAi={member.isAi} size="sm" decorative />
                                                <Link href={`/member/${member.id}`} className="truncate text-link hover:underline">
                                                    {member.name}
                                                </Link>
                                                <AiChip isAi={member.isAi} />
                                            </li>
                                        ))}
                                    </ul>
                                    {option.members.length > 0 && count > option.members.length && (
                                        <p className="mt-1 text-sm text-muted-foreground">{t('and :count more', { count: count - option.members.length })}</p>
                                    )}
                                </section>
                            );
                        })}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
