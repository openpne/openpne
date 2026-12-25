import { usePage } from '@inertiajs/react';
import { ChartColumn, Paperclip } from 'lucide-react';
import type { ReactNode } from 'react';
import { usePollWriting } from '@/components/polls/poll-field';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import { useT } from '@/lib/i18n';
import type { PollDraft } from '@/lib/polls/types';
import type { PageProps } from '@/types';

interface CommentToolsProps {
    /** The bare ImagesField the attach button opens, for a form that takes files. */
    attach?: { inputId: string; errorId: string; disabled: boolean };
    poll: PollDraft | null;
    onPoll: (poll: PollDraft | null) => void;
    errors: Partial<Record<string, string>>;
    /** The send button, and what stands beside it. */
    children: ReactNode;
}

/**
 * The one line under a comment's field: what can be attached on the left, the send button on the right,
 * so that a phone shows the button above its keyboard while the comment is written.
 */
export function CommentTools({ attach, poll, onPoll, errors, children }: CommentToolsProps) {
    const t = useT();
    const { enabledFeatures } = usePage<PageProps>().props;
    const writing = usePollWriting({ draft: poll, onChange: onPoll, errors });

    return (
        <>
            {/* Switched off meanwhile, a poll already written still has to be seen, to be taken off. */}
            {writing.row}
            <div className="flex flex-wrap items-center gap-2">
                <div className="-ml-2 flex">
                    {attach !== undefined && (
                        <Tip label={t('Attach a file')}>
                            <Button variant="ghost" size="icon" tone="muted" aria-describedby={attach.errorId} disabled={attach.disabled} onClick={() => document.getElementById(attach.inputId)?.click()}>
                                <Paperclip className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                    {enabledFeatures.polls && writing.row === null && (
                        <Tip label={t('Attach a poll')}>
                            <Button ref={writing.start} variant="ghost" size="icon" tone="muted" onClick={writing.write}>
                                <ChartColumn className="size-5" aria-hidden />
                            </Button>
                        </Tip>
                    )}
                </div>
                <div className="ml-auto flex max-w-full flex-wrap items-center justify-end gap-x-3 gap-y-1">{children}</div>
            </div>
            {writing.dialog}
        </>
    );
}
