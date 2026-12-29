import { router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useRef, useState, type KeyboardEvent, type MouseEvent, type ReactNode } from 'react';
import type { NavigationGroup } from '@/admin/admin-layout';
import { ScreenLink } from '@/admin/components/screen-link';
import { markPlace } from '@/admin/found-place';
import { find, type FinderIndex } from '@/admin/find';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { foundPhrase } from '@/lib/count-phrase';
import { focusMain } from '@/lib/focus-main';
import { useT } from '@/lib/i18n';

const rowClass = 'block rounded-field px-3 py-2 transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring';

/** The box over the sidebar. What it finds stands in the place of the menu, its children, while something is typed. */
export function Finder({ rows, onNavigate, children }: { rows: NavigationGroup[]; onNavigate?: () => void; children: ReactNode }) {
    const t = useT();
    const [text, setText] = useState('');
    const [index, setIndex] = useState<FinderIndex | null>(null);
    const [failed, setFailed] = useState(false);
    const box = useRef<HTMLInputElement>(null);
    const results = useRef<HTMLDivElement>(null);
    const typed = text.trim();
    const hits = find(typed, rows, index);
    /** Why the settings inside the screens are not among them. */
    const missing = index !== null ? null : failed ? t('The settings inside the screens could not be looked through. Reload the page and try again.') : t('Loading…');

    // Anew each time: a save may have opened or closed a screen. The names of the screens are at hand without it.
    const loading = useRef<Promise<void>>(undefined);
    const load = async () => {
        const answer = await fetch('/admin/finder', { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? (response.json() as Promise<FinderIndex>) : null))
            .catch(() => null);
        setFailed(answer === null);
        if (answer !== null) {
            setIndex(answer);
        }
    };
    const clear = () => {
        setText('');
        box.current?.focus();
    };
    /** What is typed stays until the visit is made: a form with unsaved writing may keep the reader where they are. */
    const opening = useRef(false);
    useEffect(
        () =>
            router.on('navigate', () => {
                if (!opening.current) {
                    return;
                }
                opening.current = false;
                // The link goes with the results.
                if (results.current?.contains(document.activeElement) || box.current === document.activeElement) {
                    focusMain();
                }
                setText('');
            }),
        [],
    );
    const opened = (event: MouseEvent, url: string) => {
        // To a tab or a window of its own.
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        const { pathname, hash } = new URL(url, window.location.origin);
        if (hash !== '' && pathname === window.location.pathname) {
            // No visit, which would ask about what is unsaved on this very page.
            event.preventDefault();
            setText('');
            markPlace(hash)?.scrollIntoView({ block: 'center' });
        } else {
            opening.current = true;
        }
        onNavigate?.();
    };
    const openFirst = async () => {
        await loading.current;
        // Once what has arrived is drawn.
        setTimeout(() => results.current?.querySelector('a')?.click());
    };
    const keyed = (event: KeyboardEvent) => {
        // keyCode 229: some browsers say so in place of isComposing on the key that settles a conversion.
        if (event.nativeEvent.isComposing || event.keyCode === 229) {
            return;
        }
        if (event.key === 'Enter') {
            void openFirst();
        } else if (event.key === 'Escape' && text !== '') {
            clear();
        }
    };

    return (
        <>
            {/* It stays while the menu under it scrolls. It sticks inside the padding of what scrolls, which -top-3 takes back. */}
            <div role="search" className="sticky -top-3 z-10 -mt-3 bg-background pt-3 pb-3">
                <div className="relative">
                    <Input
                        ref={box}
                        value={text}
                        aria-label={t('Find a setting or a screen')}
                        placeholder={t('Find a setting or a screen')}
                        autoComplete="off"
                        enterKeyHint="go"
                        variant="search"
                        onFocus={() => {
                            loading.current = load();
                        }}
                        onChange={(event) => setText(event.target.value)}
                        onKeyDown={keyed}
                    />
                    {text === '' ? (
                        <Search className="pointer-events-none absolute top-1/2 right-4 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
                    ) : (
                        <Button variant="ghost" size="icon" className="absolute top-1/2 right-1 size-9 -translate-y-1/2" aria-label={t('Clear what is typed')} onClick={clear}>
                            <X className="size-4" aria-hidden />
                        </Button>
                    )}
                </div>
            </div>
            <p role="status" className="sr-only">
                {typed !== '' && (missing ?? foundPhrase(t, hits.length))}
            </p>
            {typed === '' ? (
                children
            ) : (
                <div ref={results} className="text-sm">
                    {(missing || hits.length === 0) && (
                        <p className="px-3 py-2 text-muted-foreground">{missing ?? t('Nothing in the panel goes by that name.')}</p>
                    )}
                    <ul>
                        {hits.map(({ row, within }, position) => (
                            <li key={`${position} ${row.url}`}>
                                <ScreenLink screen={row} className={rowClass} onClick={(event) => opened(event, row.url)}>
                                    <span className="block wrap-anywhere">{row.label}</span>
                                    {within && <span className="block text-xs wrap-anywhere text-muted-foreground">{within}</span>}
                                </ScreenLink>
                            </li>
                        ))}
                    </ul>
                    {index && (
                        <ul className="mt-2 border-t border-border pt-2">
                            {index.records.map((screen) => (
                                <li key={screen.url}>
                                    <ScreenLink screen={{ ...screen, url: `${screen.url}?q=${encodeURIComponent(typed)}` }} className={rowClass} onClick={(event) => opened(event, screen.url)}>
                                        <span className="wrap-anywhere">{t('Look for “:text” in :screen', { text: typed, screen: screen.label })}</span>
                                    </ScreenLink>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </>
    );
}
