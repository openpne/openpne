import type { MemberRef } from '../../community/types';

export interface Todo {
    id: number;
    /** null is the member's own, which nobody else sees. */
    listId: number | null;
    /** Named only where the page is not of one group. */
    group: { id: number; name: string } | null;
    title: string;
    note: string | null;
    /** `Y-m-d`, as written on the site's clock. */
    due: string | null;
    /** To be done before the others. Everyone who sees the to-do sees it. */
    starred: boolean;
    assignee: MemberRef | null;
    done: boolean;
    /** null while it is not done, or once they have withdrawn. */
    doneBy: MemberRef | null;
    author: MemberRef | null;
    /** The talk message it was made from. */
    messageId: number | null;
}

export interface TodoList {
    id: number;
    name: string;
    /** Lines to tick alone, as of shopping: nobody is in charge and nothing has a day. */
    plain: boolean;
    /** Of those, `todos` has the latest. */
    doneCount: number;
    todos: Todo[];
}
