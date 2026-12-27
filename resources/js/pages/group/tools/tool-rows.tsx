import { Link } from '@inertiajs/react';
import { SectionRow } from '@/components/sections/section-row';
import { Timestamp } from '@/components/timestamp';
import { dangerActionClass } from '@/components/ui/danger-link';
import { CONTENT_KINDS } from '@/lib/content-kinds';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { ListedTool } from './types';
import { useDeleteTool } from './use-delete-tool';

/** `managed`: with the ways to change and delete one, which must not need the tool's own page, as a tool can make that page hang. */
export function ToolRows({ groupId, tools, managed = false }: { groupId: number; tools: ListedTool[]; managed?: boolean }) {
    const t = useT();
    const remove = useDeleteTool(groupId);

    return tools.map((tool) => (
        <SectionRow
            key={tool.id}
            href={`/groups/${groupId}/tools/${tool.id}`}
            lead={
                <span className="flex size-10 shrink-0 items-center justify-center rounded-field bg-muted text-muted-foreground">
                    <CONTENT_KINDS.tool.icon className="size-5" aria-hidden />
                </span>
            }
            title={tool.name}
            meta={
                <>
                    <span className="max-w-full truncate">{t('Added by :name', { name: tool.placedBy?.name ?? t('%Withdrawn_member%') })}</span>
                    <Timestamp at={tool.changedAt ?? tool.placedAt} preset="relative" />
                    {managed && (tool.canChange || tool.canDelete) && (
                        <span className="relative z-10 ml-auto flex gap-4 text-sm">
                            {tool.canChange && (
                                <Link href={`/groups/${groupId}/tools/${tool.id}/edit`} aria-label={`${t('Change this mini app')}: ${tool.name}`} className="touch-room-2 text-link hover:underline">
                                    {t('Change')}
                                </Link>
                            )}
                            {tool.canDelete && (
                                <button type="button" onClick={() => void remove(tool)} aria-label={`${t('Delete this mini app')}: ${tool.name}`} className={cn('touch-room-2', dangerActionClass)}>
                                    {t('Delete')}
                                </button>
                            )}
                        </span>
                    )}
                </>
            }
        />
    ));
}
