import type { MemberRef } from '@/pages/community/types';

export interface ToolRow {
    id: number;
    name: string;
    sample: string | null;
    placedBy: MemberRef | null;
    placedAt: string;
    changedBy: string | null;
    changedAt: string | null;
}

/** A row of a list, where a tool can be put right or taken away without running it. */
export interface ListedTool extends ToolRow {
    canChange: boolean;
    canDelete: boolean;
}
