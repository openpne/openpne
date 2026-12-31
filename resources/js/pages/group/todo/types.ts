import type { MemberRef } from '../../community/types';

export interface Todo {
    id: number;
    /** null is the member's own, which nobody else sees. */
    listId: number | null;
    /** Named only where the page is not of one group. */
    group: { id: number; name: string } | null;
    /** With `group`. */
    listName: string | null;
    title: string;
    note: string | null;
    /** `Y-m-d`, as written on the site's clock. */
    due: string | null;
    /** To be done before the others. Everyone who sees the to-do sees it. */
    starred: boolean;
    /** In the order its list was given; 0 for one added since, which stands above. */
    position: number;
    assignee: MemberRef | null;
    done: boolean;
    /** null while it is not done, or once they have withdrawn. */
    doneBy: MemberRef | null;
    author: MemberRef | null;
    /** The talk message it was made from. */
    messageId: number | null;
}

export interface GroupRef {
    id: number;
    name: string;
}

/** One to choose. */
export interface ListChoice {
    id: number;
    name: string;
    /** Lines to tick alone, as of shopping: nobody is in charge and nothing has a day. */
    plain: boolean;
    left: number;
    group: GroupRef;
}

/** The one that is open. */
export interface OpenList {
    /** null is what the member has to do: their own, and what is in their charge in every group. */
    id: number | null;
    name: string;
    plain: boolean;
    group: GroupRef | null;
    /** Of those, `todos` has the latest. */
    doneCount: number;
    todos: Todo[];
}
