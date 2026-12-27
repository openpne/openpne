import { ActionLink } from '@/components/ui/action-link';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { SEARCH_KIND_LABELS, type SearchKind } from '@/lib/member-chrome';

/** Where a search that found nothing would have found something, each a link that carries the keyword. */
export function FoundIn({ kinds, keyword }: { kinds: (SearchKind | 'member')[]; keyword: string }) {
    const t = useT();
    if (kinds.length === 0) {
        return null;
    }
    const query = encodeURIComponent(keyword);

    return (
        <Panel title={t('Found elsewhere')} className="mt-4">
            <div className="flex flex-wrap gap-2">
                {kinds.map((kind) => (
                    <ActionLink key={kind} href={kind === 'member' ? `/member/search?name=${query}` : `/search/${kind}?keyword=${query}`} variant="outline" size="sm">
                        {kind === 'member' ? t('Members') : t(SEARCH_KIND_LABELS[kind].key)}
                    </ActionLink>
                ))}
            </div>
        </Panel>
    );
}
