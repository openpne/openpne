import { usePage } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { changed, isStale, keep, letGo, placeOf, restored, takeUp } from '@/lib/kept-writing';
import { sendKeyComesBack } from '@/lib/send-key';
import type { PageProps } from '@/types';

const PAUSE_MS = 400;

export interface KeptWriting {
    /** Changes when the fields are replaced: a field that reads its text once, at mount, takes it as its key. */
    replaced: number;
    /** What the member finds in the form that they did not write just now; null for nothing. */
    back: { files: boolean; stale: boolean } | null;
    /** Puts the form as the site has it. */
    discard: () => void;
}

/**
 * Keeps what is written in a form and brings it back when the form is opened again.
 *
 * @param form what tells this form from every other, such as the address it is sent to; null keeps nothing
 * @param was the fields as the site gave them
 * @param now the fields as they stand
 * @param unsaved whether they hold writing that leaving would lose
 * @param replace puts other fields in the form
 * @param entry `new` for an entry that is not there yet, which is kept whole; `begun` for one that the address began, which takes up nothing
 */
export function useKeptWriting<T extends object>(form: string | null, was: T, now: T, unsaved: boolean, replace: (fields: T) => void, entry: 'edited' | 'new' | 'begun' = 'edited'): KeptWriting {
    const member = usePage<PageProps>().props.auth?.user?.id;
    const [place] = useState(() => (form === null || member === undefined ? null : placeOf(member, form)));
    // What the site has: as it gave the form, and from a save on this page as that left it.
    const begun = useRef(was);
    const edited = entry === 'edited';
    const [replaced, setReplaced] = useState(0);
    const [back, setBack] = useState<KeptWriting['back']>(null);
    const name = useRef(place === null ? '' : `${place}${Math.random().toString(36).slice(2)}`);

    const bringBack = useEffectEvent((found: Awaited<ReturnType<typeof takeUp>>) => {
        // Written in meanwhile: what is kept waits for the form to be opened again.
        if (found === null || unsaved) {
            return;
        }
        name.current = found.name;
        sendKeyComesBack(form ?? '');
        keep(found.name, found.kept);
        replace(restored(now, found.kept.fields));
        setReplaced((times) => times + 1);
        setBack({ files: found.kept.files, stale: isStale(begun.current as Record<string, unknown>, found.kept.was) });
    });
    const [takes] = useState(entry !== 'begun');
    useEffect(() => {
        if (place === null || !takes) {
            return;
        }
        let gone = false;
        void takeUp(place).then((found) => {
            if (!gone) {
                bringBack(found);
            }
        });

        return () => {
            gone = true;
        };
    }, [place, takes]);

    const write = useEffectEvent(() => {
        const kept = unsaved ? changed(begun.current as Record<string, unknown>, now as Record<string, unknown>, entry !== 'edited') : null;
        if (kept === null) {
            letGo(name.current);
        } else {
            keep(name.current, kept);
        }
    });
    useEffect(() => {
        if (place === null) {
            return;
        }
        if (!unsaved) {
            write();
            if (edited) {
                begun.current = now;
            }

            return;
        }
        const pause = setTimeout(write, PAUSE_MS);

        return () => clearTimeout(pause);
    }, [place, now, unsaved, edited]);
    useEffect(() => {
        if (place === null) {
            return;
        }
        // A phone may end the page without another word once it is out of sight.
        const now = () => document.visibilityState === 'hidden' && write();
        const leaving = () => write();
        document.addEventListener('visibilitychange', now);
        window.addEventListener('pagehide', leaving);
        // The answer may be that the sign-in ran out, and what is said then goes by what is kept.
        document.addEventListener('submit', leaving, true);

        return () => {
            document.removeEventListener('visibilitychange', now);
            window.removeEventListener('pagehide', leaving);
            document.removeEventListener('submit', leaving, true);
            // Left within the site: it was sent, or the member said to leave it.
            letGo(name.current);
        };
    }, [place]);

    return {
        replaced,
        back: unsaved ? back : null,
        discard: () => {
            letGo(name.current);
            replace(begun.current);
            setReplaced((times) => times + 1);
            setBack(null);
        },
    };
}
