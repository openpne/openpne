import { PostByline } from '@/components/post-byline';
import { CommentPager } from '@/components/comment-pager';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Pencil, Trash2 } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { ImagesField } from '@/components/images-field';
import { PollField } from '@/components/polls/poll-field';
import { Polls } from '@/components/polls/poll';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { FirstUseHint } from '@/components/row/first-use-hint';
import { RowMenu } from '@/components/row/row-menu';
import { RowSheetHost } from '@/components/row/row-sheet-host';
import { useRowSheet } from '@/components/row/use-row-sheet';
import { useRowActionsHint } from '@/lib/use-row-actions-hint';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { RichBody } from '@/components/rich-body';
import { Heading } from '@/components/ui/heading';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { List, Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { commentsPhrase } from '@/lib/count-phrase';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useOwnComment } from '@/lib/use-own-comment';
import { useLandedRow } from '@/lib/use-landed-row';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import type { PageProps } from '@/types';
import { DiaryCommentRow } from './comment-row';
import { diaryCommentReactionEndpoints, diaryReactionEndpoints } from './reactions';
import { diaryThreadLink } from './thread-link';
import type { DiaryDetail, DiaryNeighbor, DiaryThread } from './types';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';
import type { PollDraft } from '@/lib/polls/types';

interface ShowProps extends PageProps {
    diary: DiaryDetail;
    thread: DiaryThread;
    older: DiaryNeighbor | null; // older entry by the same author
    newer: DiaryNeighbor | null; // newer entry by the same author
    reactionVocabulary: ReactionOption[];
    /** Fresh per render: a comment posted or deleted re-renders the page under the same URL. */
    renderGeneration: string;
}

export default function DiaryShow() {
    const t = useT();
    const confirm = useConfirm();
    const { diary, thread, older, newer, auth, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const isOwner = auth.user?.id === diary.author.id;
    // Two rows of state, one per endpoint set: the entry and its comments are reacted to on different URLs.
    const sheet = useRowSheet();
    const hint = useRowActionsHint();
    const landed = useLandedRow();
    const diaryReactions = useReactions(diaryReactionEndpoints, renderGeneration);
    const commentReactions = hint.learnedFrom(useReactions(diaryCommentReactionEndpoints, renderGeneration));
    const canReact = auth.user !== null;
    const threadLink = (page: number, ascending: boolean) => diaryThreadLink(diary.id, thread.size, page, ascending);

    const form = useForm({ body: '', images: [] as File[], poll: null as PollDraft | null });
    useUnsavedGuard(form.isDirty);
    const rows = useRef<HTMLUListElement>(null);
    const toOwnComment = useOwnComment(rows);
    const [shrinking, setShrinking] = useState(false);
    // From the pick on: a comment sent during the shrink goes by itself when that ends, a question asked meanwhile still open.
    const commentSending = form.processing || shrinking;
    const submitComment = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/diary/${diary.id}/comment/create`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('body', 'images', 'poll');
                focusAfterSend(document.getElementById('comment_body'));
                toOwnComment();
            },
        });
    };

    const deleteDiary = async () => {
        if (await confirm({ title: t('Delete this %diary%?'), description: diary.label, confirmLabel: t('Delete'), danger: true })) {
            router.post(`/diary/delete/${diary.id}`);
        }
    };

    const deleteComment = async (commentId: number, opener: HTMLElement | null = null) => {
        if (await confirm({ title: t('Delete this comment?'), confirmLabel: t('Delete'), danger: true, opener })) {
            // Beside a comment on its way, not in its place: its dropped answer would leave the text in the form, to be sent twice.
            router.post(`/diary/comment/delete/${commentId}`, {}, { preserveScroll: true, async: commentSending, showProgress: true });
        }
    };

    return (
        <PostHere value={auth.user && !commentSending ? postComment(`/diary/${diary.id}/comment/create`) : null}>
            <Head title={diary.label} />
            {diary.title === '' ? <h1 className="sr-only">{diary.label}</h1> : <Heading variant="page">{diary.title}</Heading>}

            <Panel bodyClassName="space-y-4">
                {/* A guest's way to the author is the author's entries, open to them whenever this one is (docs/internals/modern-frame.md, "Signed-out visitors"). */}
                <PostByline author={diary.author} href={auth.user ? undefined : `/diary/listMember/${diary.author.id}`} at={diary.createdAt} menu={<RowMenu link={`/diary/${diary.id}`} items={isOwner ? [{ label: t('Edit'), icon: Pencil, href: `/diary/edit/${diary.id}` }, { label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void deleteDiary() }] : []} />} />

                <RichBody body={diary.body} bodyHtml={diary.bodyHtml} />

                <LinkCard card={diary.linkCard} control={diary.linkCardControl} />

                <YoutubeVideos videos={diary.videos} />
                <Polls of={diary} />

                <ImageGrid images={diary.images} variant="post" className="mt-1" />
                <FileChips files={diary.files} className="mt-2" />

                <DetailReactionChips reactions={rowReactions(diary.id, diary.reactions, reactionVocabulary, canReact ? diaryReactions : null)} />

            </Panel>

            {(older || newer) && (
                <nav className="flex items-center justify-between gap-3" aria-label={t('%Diary% navigation')}>
                    {older ? (
                        <Link href={`/diary/${older.id}`} className="group flex min-h-11 min-w-0 flex-1 items-center gap-1.5">
                            <ChevronLeft className="size-4 shrink-0 text-link" aria-hidden />
                            <span className="min-w-0">
                                <span className="block text-xs text-muted-foreground">{t('Older %Diary%')}</span>
                                <span className="block truncate text-sm text-link group-hover:underline">{older.label}</span>
                            </span>
                        </Link>
                    ) : (
                        <span className="flex-1" />
                    )}
                    {newer ? (
                        <Link href={`/diary/${newer.id}`} className="group flex min-h-11 min-w-0 flex-1 items-center justify-end gap-1.5 text-right">
                            <span className="min-w-0">
                                <span className="block text-xs text-muted-foreground">{t('Newer %Diary%')}</span>
                                <span className="block truncate text-sm text-link group-hover:underline">{newer.label}</span>
                            </span>
                            <ChevronRight className="size-4 shrink-0 text-link" aria-hidden />
                        </Link>
                    ) : (
                        <span className="flex-1" />
                    )}
                </nav>
            )}

            {thread.total > 0 && (
                <>
                {thread.comments.length > 0 && <FirstUseHint visible={hint.visible && reactionVocabulary.length > 0} onDismiss={hint.dismiss} />}
                <Panel title={commentsPhrase(t, thread.total)} flush>
                    <CommentPager pages={thread} link={threadLink} />
                    <List ref={rows}>
                        {thread.comments.map((comment) => (
                            <DiaryCommentRow
                                key={comment.id}
                                comment={comment}
                                highlighted={landed === `comment-${comment.id}`}
                                linkAuthor={auth.user !== null}
                                onDelete={deleteComment}
                                reactions={rowReactions(comment.id, comment.reactions, reactionVocabulary, canReact ? commentReactions : null)}
                                onOpenActions={(row) => {
                                    hint.dismiss();
                                    sheet.open(comment.id, row);
                                }}
                            />
                        ))}
                    </List>
                </Panel>
                </>
            )}

            {/* The thread is readable on a web-public entry; commenting needs an account. */}
            {auth.user && (
            <Panel title={t('Post a comment')}>
                <form onSubmit={submitComment} className="space-y-3">
                    {diary.visibility === 'open' && (
                        <p className="text-sm text-muted-foreground">{t('Your comment is visible to everyone on the web.')}</p>
                    )}
                    <Field label={t('Comment')} htmlFor="comment_body" error={form.errors.body}>
                        <Textarea id="comment_body" required={form.data.poll === null} rows={8} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} />
                    </Field>
                    <ImagesField id="comment_images" label={t('Attachments')} files={form.data.images} onChange={(files) => form.setData('images', files)} errors={form.errors} onBusy={setShrinking} />
                    <PollField draft={form.data.poll} onChange={(poll) => form.setData('poll', poll)} errors={form.errors} />
                    <Button type="submit" loading={form.processing} disabled={form.data.poll === null && form.data.body.trim() === ''}>
                        {t('Post comment')}
                    </Button>
                </form>
            </Panel>
            )}

            {diaryReactions.reactorsFor !== null && <ReactorsDialog url={diaryReactions.reactorsUrl(diaryReactions.reactorsFor)} emoji={diaryReactions.reactorsEmoji} returnFocusTo={diaryReactions.reactorsOpener} onClose={diaryReactions.closeReactors} />}
            {commentReactions.reactorsFor !== null && <ReactorsDialog url={commentReactions.reactorsUrl(commentReactions.reactorsFor)} emoji={commentReactions.reactorsEmoji} returnFocusTo={commentReactions.reactorsOpener} onClose={commentReactions.closeReactors} />}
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
                        chips: canReact ? commentReactions.chips(comment.id, comment.reactions) : comment.reactions,
                        vocabulary: reactionVocabulary,
                        canReact,
                        onToggle: (emoji, mine) => commentReactions.toggle(comment.id, emoji, mine),
                        // The names are read on a route a guest cannot reach, so a guest is not offered them.
                        onShowReactors: canReact ? (opener) => commentReactions.showReactors(comment.id, undefined, opener) : undefined,
                        onDelete: comment.deletable ? (opener) => void deleteComment(comment.id, opener) : undefined,
                    };
                }}
            />
        </PostHere>
    );
}
