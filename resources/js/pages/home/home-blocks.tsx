import { Fragment, type ReactNode } from 'react';

/** One block the administrator may move or leave out (App\Features\Home\HomeBlocks). */
export interface HomeBlock {
    id: string;
    shown: boolean;
}

const previewing = (): boolean => document.documentElement.hasAttribute('data-look-preview');

/** The blocks of a home page in the site's order. Only the look editor's preview gets a box around each, to be pointed at. */
export function HomeBlocks({ order, blocks }: { order?: HomeBlock[]; blocks: Record<string, ReactNode> }) {
    return (order ?? Object.keys(blocks).map((id) => ({ id, shown: true })))
        .filter((block) => block.shown)
        .map(({ id }) =>
            previewing() ? (
                <div key={id} data-look={`block:${id}`} className="space-y-4 empty:hidden">
                    {blocks[id]}
                </div>
            ) : (
                <Fragment key={id}>{blocks[id]}</Fragment>
            ),
        );
}
