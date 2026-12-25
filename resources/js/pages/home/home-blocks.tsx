import { Fragment, type ReactNode } from 'react';

/** One block the administrator may move or leave out (App\Features\Home\HomeBlocks). */
export interface HomeBlock {
    id: string;
    shown: boolean;
}

const previewing = (): boolean => document.documentElement.hasAttribute('data-look-preview');

/** Read live and about today or later, so no part of the day the band names. */
const LIVE = ['joinedEvents', 'birthdays'];

/**
 * The blocks of a home page in the site's order. Only the look editor's preview gets a box around each, to be pointed at.
 * `greeting` leads them, below the member's own events where those come first. `band` names the day of the blocks under
 * it, and stands above the first of those that has something to show.
 */
export function HomeBlocks({ order, blocks, greeting, band }: { order?: HomeBlock[]; blocks: Record<string, ReactNode>; greeting?: ReactNode; band?: ReactNode }) {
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
    const firstOfDay = shown.findIndex(({ id }) => !LIVE.includes(id) && Boolean(blocks[id]));
    const lead = band ? (firstOfDay === -1 ? shown.length : firstOfDay) : order?.[0]?.id === 'joinedEvents' && order[0].shown ? 1 : 0;

    return (
        <>
            {drawn.slice(0, lead)}
            {band}
            {greeting}
            {drawn.slice(lead)}
        </>
    );
}
