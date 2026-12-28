import { useRef } from 'react';
import { CommentTools } from '@/components/compose/comment-tools';
import { WritingBack } from '@/components/compose/writing-back';
import { ImagesField } from '@/components/images-field';
import { Button } from '@/components/ui/button';
import { SubmitKeyTip } from '@/components/ui/submit-key-tip';
import { Field } from '@/components/ui/field';
import { Panel } from '@/components/ui/surface';
import { Textarea } from '@/components/ui/textarea';
import { useAutoGrow } from '@/lib/auto-grow';
import { useT } from '@/lib/i18n';
import { MAX_POST_IMAGES } from '@/lib/image-picks';
import { useSendInSight } from '@/lib/send-in-sight';
import type { CommentForm as CommentFormState } from '@/lib/use-comment-form';

const FILES_ID = 'comment_images';

/** The comment form of a diary, a topic or an event. */
export function CommentForm({ of, title, note, held = false }: { of: CommentFormState; title: string; note?: string; held?: boolean }) {
    const t = useT();
    const { form, writing, stickers, sending, setShrinking, submit } = of;
    const { body, images, poll } = form.data;
    const field = useRef<HTMLTextAreaElement>(null);
    useAutoGrow(field, body);
    useSendInSight(field, images.length === 0 ? body : `${body}\n${images.length}`);

    return (
        <Panel title={title}>
            <form onSubmit={submit} className="space-y-2">
                {note !== undefined && <p className="text-sm text-muted-foreground">{note}</p>}
                {/* The text shows itself; missing pictures would not. */}
                {writing.back?.files && <WritingBack of={writing} />}
                <Field htmlFor="comment_body" error={form.errors.body}>
                    <Textarea ref={field} aria-label={t('Comment')} placeholder={t('Comment')} required={poll === null} rows={3} variant="growing" value={body} onChange={(e) => form.setData('body', e.target.value)} />
                </Field>
                <ImagesField bare id={FILES_ID} label={t('Attachments')} files={images} onChange={(files) => form.setData('images', files)} errors={form.errors} onBusy={setShrinking} />
                <CommentTools attach={{ inputId: FILES_ID, errorId: `${FILES_ID}-error`, disabled: sending || images.length >= MAX_POST_IMAGES }} poll={poll} onPoll={(next) => form.setData('poll', next)} errors={form.errors} stickers={stickers} held={held || sending}>
                    <SubmitKeyTip>
                        <Button type="submit" loading={form.processing} disabled={held || stickers?.sending || (poll === null && body.trim() === '')}>
                            {t('Post comment')}
                        </Button>
                    </SubmitKeyTip>
                </CommentTools>
            </form>
        </Panel>
    );
}
