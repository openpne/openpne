import { router } from '@inertiajs/react';
import type { ReactNode, RefObject } from 'react';
import { CommentPager } from '@/components/comment-pager';
import { useConfirm } from '@/components/confirm-dialog';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { FirstUseHint } from '@/components/row/first-use-hint';
import { RowSheetHost } from '@/components/row/row-sheet-host';
import { useRowSheet } from '@/components/row/use-row-sheet';
import { List, Panel } from '@/components/ui/surface';
import { commentsPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { rowReactions } from '@/lib/reactions/row';
import { type ReactionEndpoints, useReactions } from '@/lib/reactions/use-reactions';
import { useLandedRow } from '@/lib/use-landed-row';
import { useRowActionsHint } from '@/lib/use-row-actions-hint';
import type { TopicThread } from '@/pages/community/types';
import { BoardCommentRow } from '@/pages/group/board-comment-row';
import type { ReactionOption } from '@/lib/reactions/types';

interface BoardCommentsProps {
    /** `/topics` or `/events`, which every address of a post and of its comments starts with. */
    board: '/topics' | '/events';
    postId: number;
    thread: TopicThread;
    canComment: boolean;
    /** The comment form's post is on its way. */
    sending: boolean;
    /** Holds the rows, for the page to find one. */
    rows: RefObject<HTMLUListElement | null>;
    reactionEndpoints: ReactionEndpoints;
    reactionVocabulary: ReactionOption[];
    renderGeneration: string;
    /** The comment form, or the notice in its place, under the list. */
    children: ReactNode;
}

/** A topic's comments and an event's: the list with its pager, the reactions on a row, and its actions. */
export function BoardComments({ board, postId, thread, canComment, sending, rows, reactionEndpoints, reactionVocabulary, renderGeneration, children }: BoardCommentsProps) {
    const t = useT();
    const confirm = useConfirm();
    const sheet = useRowSheet();
    const hint = useRowActionsHint();
    const landed = useLandedRow();
    const reactions = hint.learnedFrom(useReactions(reactionEndpoints, renderGeneration));

    // Mirror the OpenPNE 3 pager URL: order dropped when default (desc), page dropped when 1.
    const threadLink = (page: number, ascending: boolean) => {
        const params = new URLSearchParams();
        if (ascending) params.set('order', 'asc');
        if (page > 1) params.set('page', String(page));
        const qs = params.toString();
        return `${board}/${postId}${qs ? `?${qs}` : ''}`;
    };

    const deleteComment = async (commentId: number, opener: HTMLElement | null = null) => {
        if (await confirm({ title: t('Delete this comment?'), confirmLabel: t('Delete'), danger: true, opener })) {
            // Beside a comment on its way, not in its place: its dropped answer would leave the text in the form, to be sent twice.
            router.post(`${board}/comments/${commentId}/delete`, {}, { preserveScroll: true, async: sending, showProgress: true });
        }
    };

    return (
        <>
            {canComment && thread.comments.length > 0 && <FirstUseHint visible={hint.visible && reactionVocabulary.length > 0} onDismiss={hint.dismiss} />}
            <Panel title={commentsPhrase(t, thread.total)} flush>
                <CommentPager pages={thread} link={threadLink} />

                {thread.comments.length === 0 ? (
                    <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No comments yet.')}</p>
                ) : (
                    <List ref={rows}>
                        {thread.comments.map((comment) => (
                            <BoardCommentRow
                                key={comment.id}
                                comment={comment}
                                highlighted={landed === `comment-${comment.id}`}
                                onDelete={deleteComment}
                                reactions={rowReactions(comment.id, comment.reactions, reactionVocabulary, canComment ? reactions : null)}
                                onOpenActions={(row) => {
                                    hint.dismiss();
                                    sheet.open(comment.id, row);
                                }}
                            />
                        ))}
                    </List>
                )}
            </Panel>

            {children}

            {reactions.reactorsFor !== null && <ReactorsDialog url={reactions.reactorsUrl(reactions.reactorsFor)} emoji={reactions.reactorsEmoji} returnFocusTo={reactions.reactorsOpener} onClose={reactions.closeReactors} />}
            <RowSheetHost
                sheet={sheet}
                spec={(id) => {
                    const comment = thread.comments.find((candidate) => candidate.id === id);
                    if (comment === undefined) {
                        return null;
                    }

                    return {
                        body: comment.body,
                        author: comment.author,
                        createdAt: comment.createdAt,
                        images: comment.images,
                        files: comment.files,
                        chips: canComment ? reactions.chips(comment.id, comment.reactions) : comment.reactions,
                        vocabulary: reactionVocabulary,
                        canReact: canComment,
                        onToggle: (emoji, mine) => reactions.toggle(comment.id, emoji, mine),
                        onShowReactors: canComment ? (opener) => reactions.showReactors(comment.id, undefined, opener) : undefined,
                        onDelete: comment.deletable ? (opener) => void deleteComment(comment.id, opener) : undefined,
                    };
                }}
            />
        </>
    );
}
