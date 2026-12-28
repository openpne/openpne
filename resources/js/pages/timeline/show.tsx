import { PostByline } from '@/components/post-byline';
import { LinkCard } from '@/components/link-card';
import { YoutubeVideos } from '@/components/youtube-videos';
import { Polls } from '@/components/polls/poll';
import { Head, useForm, usePage } from '@inertiajs/react';
import { useId, useRef, type FormEvent } from 'react';
import { Pencil, Trash2 } from 'lucide-react';
import { FileChips } from '@/components/file-chip';
import { ImageGrid } from '@/components/image-grid';
import { CommentTools } from '@/components/compose/comment-tools';
import { MentionTextarea } from '@/components/compose/mention-textarea';
import { Heading } from '@/components/ui/heading';
import { EntityText } from '@/components/entity-text';
import { DetailReactionChips } from '@/components/reactions/reaction-bar';
import { FirstUseHint } from '@/components/row/first-use-hint';
import { RowMenu } from '@/components/row/row-menu';
import { RowSheetHost } from '@/components/row/row-sheet-host';
import { useRowSheet } from '@/components/row/use-row-sheet';
import { useRowActionsHint } from '@/lib/use-row-actions-hint';
import { ReactorsDialog } from '@/components/reactions/reactors-dialog';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { LoadBothWays } from '@/components/load-older';
import { List, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { focusAfterSend } from '@/lib/keep-focus';
import { useOwnComment } from '@/lib/use-own-comment';
import { useBriefly } from '@/lib/use-landed-row';
import { useKeptWriting } from '@/lib/use-kept-writing';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';
import { rowReactions } from '@/lib/reactions/row';
import { useReactions } from '@/lib/reactions/use-reactions';
import { toPayload, type DraftMention } from '@/lib/mention-draft';
import type { OfferedStickers } from '@/lib/stickers/layout';
import { useCommentStickers } from '@/lib/stickers/use-comment-stickers';
import type { PageProps } from '@/types';
import { BodyCounter, overBodyLimit } from './body-counter';
import { useDeleteTimelinePost } from './post-card';
import { timelineReactionEndpoints } from './reactions';
import { TimelineReplyRow } from './reply-row';
import type { TimelinePostEntry } from './types';
import { useEditTimelinePost } from './use-edit-post';
import { useReadingPlace } from './use-reading-place';
import type { ReactionOption } from '@/lib/reactions/types';
import { PostHere, postComment } from '@/lib/polls/post-here';
import type { PollDraft } from '@/lib/polls/types';

interface ShowProps extends PageProps {
    post: TimelinePostEntry;
    /** Oldest first: a window of the thread, which grows both ways. */
    replies: { data: TimelinePostEntry[] };
    /** The reply the address asked for, which may be gone. */
    landedOn: number | null;
    canPost: boolean;
    /** What a reply may be sent as; null while the site has stickers switched off, and while replies are not taken. */
    stickers: OfferedStickers | null;
    reactionVocabulary: ReactionOption[];
    /** Fresh on every server render, so a reply posted or deleted resets what a write was answered with. */
    renderGeneration: string;
}

export default function TimelineShow() {
    const t = useT();
    const { post, replies: thread, landedOn, canPost, stickers: offeredStickers, reactionVocabulary, renderGeneration } = usePage<ShowProps>().props;
    const { scrollProps } = usePage();
    const replies = thread.data;
    const rows = useRef<HTMLUListElement>(null);
    const landedRow = useBriefly(landedOn);
    const toOwnReply = useOwnComment(rows);
    useReadingPlace(rows, post.id, replies, landedOn, renderGeneration);
    // A window whose replies are all gone still has a way on.
    const drawsReplies = replies.length > 0 || Boolean(scrollProps?.replies?.previousPage) || Boolean(scrollProps?.replies?.nextPage);
    const remove = useDeleteTimelinePost();
    const { edit, dialog: editDialog } = useEditTimelinePost();
    const sheet = useRowSheet();
    const hint = useRowActionsHint();
    const reactions = useReactions(timelineReactionEndpoints, renderGeneration);
    // The replies are rows the hint speaks of; the post itself is not.
    const rowsReactions = hint.learnedFrom(reactions);
    const rootReactions = rowReactions(post.id, post.reactions, reactionVocabulary, reactions);
    // The tab title keeps the author context; the on-screen h1 is generic — the author's name is
    // already in the header above and on the post card below.
    const headTitle = t(":name's %activity%", { name: post.author.name });
    const counterId = useId();
    const begun = { body: '', mentions: [] as DraftMention[], poll: null as PollDraft | null };
    const form = useForm(begun);
    useUnsavedGuard(form.isDirty);

    const sent = () => {
        focusAfterSend(document.getElementById('reply_body'));
        toOwnReply();
    };
    const replyUrl = `/timeline/${post.id}/reply`;
    useKeptWriting(replyUrl, begun, form.data, form.isDirty, form.setData, 'new');
    const stickers = useCommentStickers(offeredStickers, {
        url: replyUrl,
        body: form.data.body,
        extra: (fromField) => (fromField ? { mentions: toPayload(form.data.mentions, form.data.body) } : {}),
        replace: true,
        onSent: (fromField) => {
            if (fromField) {
                form.reset('body', 'mentions');
            }
            sent();
        },
    });
    const sending = form.processing || (stickers?.sending ?? false);

    const submitReply = (e: FormEvent) => {
        e.preventDefault();
        // See timeline/new.tsx: the draft is UTF-16 offsets, the request is code-point ranges.
        form.transform((data) => ({ ...data, mentions: toPayload(data.mentions, data.body) }));
        form.post(replyUrl, {
            // The address may name the reply that was being read; it is the same page, and no step for Back.
            replace: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('body', 'mentions', 'poll');
                sent();
            },
        });
    };

    return (
        <PostHere value={canPost && !sending ? postComment(replyUrl) : null}>
            <Head title={headTitle} />
            <Heading variant="page">{t('Post detail')}</Heading>

            <Panel bodyClassName="space-y-2">
                <PostByline author={post.author} href={`/member/${post.author.id}/timeline`} at={post.createdAt} edited={post.editedAt !== null} menu={<RowMenu link={`/timeline/${post.id}`} items={[post.canEdit ? { label: t('Edit'), icon: Pencil, onSelect: () => edit(post) } : null, post.canDelete ? { label: t('Delete'), icon: Trash2, destructive: true, onSelect: () => void remove(post) } : null]} />} />
                <p className="whitespace-pre-wrap break-words">
                    <EntityText text={post.body} mentions={post.mentions} tags={post.tags} />
                </p>
                <LinkCard card={post.linkCard} control={post.linkCardControl} />
                <YoutubeVideos videos={post.videos} />
                <Polls of={post} />
                <ImageGrid images={post.images} variant="post" />
                <FileChips files={post.files} className="mt-2" />
                <DetailReactionChips reactions={rootReactions} />
            </Panel>

            {drawsReplies && (
                <>
                <FirstUseHint visible={hint.visible && reactionVocabulary.length > 0} onDismiss={hint.dismiss} />
                <Panel flush>
                    <LoadBothWays
                        data="replies"
                        generation={renderGeneration}
                        items={rows}
                        earlier={{ label: t('Load earlier replies'), end: t('No earlier replies.') }}
                        later={{ label: t('Load later replies'), end: t('No later replies.') }}
                    >
                    <List ref={rows}>
                        {replies.map((reply) => (
                            <TimelineReplyRow
                                key={reply.id}
                                reply={reply}
                                highlighted={reply.id === landedRow}
                                onEdit={() => edit(reply)}
                                onDelete={() => void remove(reply, null, 'reply')}
                                reactions={rowReactions(reply.id, reply.reactions, reactionVocabulary, rowsReactions)}
                                onOpenActions={(row) => {
                                    hint.dismiss();
                                    sheet.open(reply.id, row);
                                }}
                            />
                        ))}
                    </List>
                    </LoadBothWays>
                </Panel>
                </>
            )}

            {canPost && (
            <Panel overflow="visible">
                <form onSubmit={submitReply} className="space-y-2">
                    <Field htmlFor="reply_body" error={form.errors.body}>
                        <MentionTextarea
                            aria-label={t('Reply')}
                            placeholder={t('Reply')}
                            required={form.data.poll === null}
                            rows={3}
                            autoGrow
                            keepSend
                            popup="roomier"
                            variant="growing"
                            aria-describedby={counterId}
                            value={form.data.body}
                            onChange={(body) => form.setData('body', body)}
                            mentions={form.data.mentions}
                            onMentionsChange={(mentions) => form.setData('mentions', mentions)}
                        />
                    </Field>
                    <CommentTools poll={form.data.poll} onPoll={(poll) => form.setData('poll', poll)} errors={form.errors} stickers={stickers} held={form.processing}>
                        <BodyCounter id={counterId} body={form.data.body} />
                        <SubmitKeyTip>
                            <Button type="submit" loading={form.processing} disabled={stickers?.sending || (form.data.poll === null && form.data.body.trim() === '') || overBodyLimit(form.data.body)}>
                                {t('Reply')}
                            </Button>
                        </SubmitKeyTip>
                    </CommentTools>
                </form>
            </Panel>
            )}
            {reactions.reactorsFor !== null && <ReactorsDialog url={reactions.reactorsUrl(reactions.reactorsFor)} emoji={reactions.reactorsEmoji} returnFocusTo={reactions.reactorsOpener} onClose={reactions.closeReactors} />}
            {editDialog}
            <RowSheetHost
                sheet={sheet}
                spec={(id) => {
                    const reply = replies.find((candidate) => candidate.id === id);
                    if (reply === undefined) {
                        return null;
                    }

                    return {
                        body: reply.body,
                        author: reply.author,
                        createdAt: reply.createdAt,
                        images: reply.images,
                        files: reply.files,
                        chips: rowsReactions.chips(reply.id, reply.reactions),
                        vocabulary: reactionVocabulary,
                        canReact: true,
                        onToggle: (emoji, mine) => rowsReactions.toggle(reply.id, emoji, mine),
                        onShowReactors: (opener) => reactions.showReactors(reply.id, undefined, opener),
                        onEdit: reply.canEdit ? (opener) => edit(reply, opener) : undefined,
                        onDelete: reply.canDelete ? (opener) => void remove(reply, opener, 'reply') : undefined,
                    };
                }}
            />
        </PostHere>
    );
}
