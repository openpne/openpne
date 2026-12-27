import { Fragment, type ReactNode } from 'react';

/** One block the administrator may move or leave out (App\Features\Home\HomeBlocks). */
export interface HomeBlock {
    id: string;
    shown: boolean;
}

const previewing = (): boolean => document.documentElement.hasAttribute('data-look-preview');

/** About today, so no part of the day the band names. */
const TODAY = ['birthdays', 'yearReview'];

/**
 * The blocks of a home page in the site's order. Only the look editor's preview gets a box around each, to be pointed at.
 * `band` names the day of the blocks under it, and stands above the first of those that has something to show.
 */
export function HomeBlocks({ order, blocks, band }: { order?: HomeBlock[]; blocks: Record<string, ReactNode>; band?: ReactNode }) {
    const shown = (order ?? Object.keys(blocks).map((id) => ({ id, shown: true }))).filter((block) => block.shown);
    const drawn = shown.map(({ id }) =>
        previewing() ? (
            <div key={id} data-look={`block:${id}`} className="space-y-4 empty:hidden">
                {blocks[id]}
            </div>
        ) : (
            <Fragment key={id}>{blocks[id]}</Fragment>
        ),
    );
    const firstOfDay = shown.findIndex(({ id }) => !TODAY.includes(id) && Boolean(blocks[id]));
    const lead = firstOfDay === -1 ? shown.length : firstOfDay;

    return (
        <>
            {drawn.slice(0, lead)}
            {band}
            {drawn.slice(lead)}
        </>
    );
}
