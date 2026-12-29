import { Search, X } from 'lucide-react';
import { useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import type { NavigationGroup } from '@/admin/admin-layout';
import { ScreenLink } from '@/admin/components/screen-link';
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
    const box = useRef<HTMLInputElement>(null);
    const results = useRef<HTMLDivElement>(null);
    const typed = text.trim();
    const hits = find(typed, rows, index);

    // Anew each time: a save may have opened or closed a screen. The names of the screens are at hand without it.
    const loading = useRef<Promise<void>>(undefined);
    const load = async () => {
        try {
            const response = await fetch('/admin/finder', { headers: { Accept: 'application/json' } });
            if (response.ok) {
                setIndex((await response.json()) as FinderIndex);
            }
        } catch {
            // Offline, or the panel asks for the password again: the next visit says so.
        }
    };
    const clear = () => {
        setText('');
        box.current?.focus();
    };
    const opened = () => {
        setText('');
        // The link goes with the results.
        focusMain();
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
            // Not the menu of a phone with it.
            event.stopPropagation();
            event.nativeEvent.stopImmediatePropagation();
            clear();
        }
    };

    return (
        <>
            {/* It stays while the menu under it scrolls. */}
            <div role="search" className="sticky top-0 z-10 -mt-3 bg-background pt-3 pb-3">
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
                {typed !== '' && foundPhrase(t, hits.length)}
            </p>
            {typed === '' ? (
                children
            ) : (
                <div ref={results} className="text-sm">
                    {hits.length === 0 && <p className="px-3 py-2 text-muted-foreground">{t('Nothing in the panel goes by that name.')}</p>}
                    <ul>
                        {hits.map(({ row, within }, position) => (
                            <li key={`${position} ${row.url}`}>
                                <ScreenLink screen={row} className={rowClass} onClick={opened}>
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
                                    <ScreenLink screen={{ ...screen, url: `${screen.url}?q=${encodeURIComponent(typed)}` }} className={rowClass} onClick={opened}>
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
