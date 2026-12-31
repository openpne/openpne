import { Link } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { CommunityImage } from '@/components/community-image';
import { CountBadge } from '@/components/entry-row';
import { ListRow, stretchedLink } from '@/components/ui/surface';
import { membersPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import type { CommunitySummary } from './types';

export function CommunityRow({ group }: { group: CommunitySummary }) {
    const t = useT();

    return (
        <ListRow rowLink chevron>
            <CommunityImage name={group.name} src={group.imageUrl} color={group.color} className="size-12" decorative />
            <div className="min-w-0 flex-1">
                <p className="wrap-anywhere text-foreground">
                    <Link href={`/groups/${group.id}`} className={stretchedLink}>
                        {group.name}
                    </Link>
                </p>
                <p className="flex min-w-0 items-center gap-1.5 text-xs text-muted-foreground">
                    {group.category && (
                        <>
                            <span className="truncate">{group.category.name}</span>
                            <span aria-hidden>·</span>
                        </>
                    )}
                    <CountBadge
                        icon={Users}
                        count={group.memberCount}
                        srLabel={membersPhrase(t, group.memberCount)}
                    />
                </p>
                {group.description && (
                    <p className="line-clamp-2 wrap-anywhere text-sm text-muted-foreground">{group.description}</p>
                )}
            </div>
        </ListRow>
    );
}
