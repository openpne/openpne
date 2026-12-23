import { router } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import { EditBodyDialog } from '@/components/compose/edit-body-dialog';
import { useT } from '@/lib/i18n';
import { postEdit } from '@/lib/post-edit';
import { BodyCounter, overBodyLimit } from './body-counter';
import { withEditedPost } from './edited-post';
import type { TimelinePostEntry } from './types';

/** One dialog for the page's posts and replies: `edit` opens it over one, and `dialog` is drawn once. */
export function useEditTimelinePost(): { edit: (post: TimelinePostEntry, opener?: HTMLElement | null) => void; dialog: ReactNode } {
    const t = useT();
    const [editing, setEditing] = useState<{ post: TimelinePostEntry; opener: HTMLElement | null } | null>(null);

    return {
        edit: (post, opener = null) => setEditing({ post, opener: opener ?? (document.activeElement instanceof HTMLElement ? document.activeElement : null) }),
        dialog: editing !== null && (
            <EditBodyDialog
                key={editing.post.id}
                title={t('Edit post')}
                body={editing.post.body}
                mentions={editing.post.mentions}
                isTooLong={overBodyLimit}
                counter={(id, body) => <BodyCounter id={id} body={body} />}
                onSave={async (body, mentions) => {
                    const { post } = await postEdit<{ post: TimelinePostEntry }>(`/timeline/update/${editing.post.id}`, body, mentions);
                    router.replace({ preserveScroll: true, preserveState: true, props: (props) => withEditedPost(props, post) });
                }}
                opener={editing.opener}
                onClose={() => setEditing(null)}
            />
        ),
    };
}
