import { router, usePage } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { LoadOlder } from '@/components/load-older';
import { SearchSubmitButton } from '@/components/search-submit-button';
import { StreamHead } from '@/components/stream-empty';
import { Input } from '@/components/ui/input';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { useSearchDraft } from '@/lib/search-draft';
import { useDateFormat } from '@/lib/use-date-format';

/** `searchedTo` is the site's day the last request read when it stopped short of a full page; null at a full page or the end. */
export interface SearchEntries<Row> {
    data: Row[];
    searchedTo: string | null;
}

/** Not to be keyed on the keyword: a submit keeps the page's state, so the box keeps its focus and what is typed meanwhile. */
export function KeywordSearchForm({ action, keyword, placeholder, autoFocus }: { action: string; keyword: string; placeholder: string; autoFocus?: boolean }) {
    const t = useT();
    const [input, setInput] = useState(keyword);
    const [searching, setSearching] = useState(false);
    useSearchDraft(input);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        router.get(action, input === '' ? {} : { keyword: input }, {
            preserveState: true,
            onStart: () => setSearching(true),
            onFinish: () => setSearching(false),
        });
    };

    return (
        <form onSubmit={submit} role="search">
            <div className="relative">
                <label htmlFor="search_keyword" className="sr-only">
                    {t('Keyword')}
                </label>
                <Input
                    id="search_keyword"
                    type="search"
                    enterKeyHint="search"
                    placeholder={placeholder}
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    variant="search"
                    autoFocus={autoFocus}
                />
                <SearchSubmitButton loading={searching} />
            </div>
        </form>
    );
}

/** The list a search read in windows answers with (docs/internals/search.md, "One window per request"), in the page's `entries` prop. */
export function KeywordResults({
    keyword,
    entries,
    generation,
    headUrl,
    nothing,
    foundIn,
    elsewhere,
    children,
}: {
    keyword: string;
    entries: SearchEntries<unknown>;
    generation: string;
    headUrl: string | null;
    /** What to say when nothing matched, where more than the keyword is worth naming. */
    nothing?: string;
    /** Said right under it: where the same search does find something. */
    foundIn?: ReactNode;
    /** Where else to look, under either way of having found nothing. */
    elsewhere?: string;
    /** The rows, drawn only when there are any. */
    children: ReactNode;
}) {
    const t = useT();
    const date = useDateFormat();
    const { scrollProps } = usePage();
    const { searchedTo } = entries;
    const found = entries.data.length > 0;

    return (
        <>
            <StreamHead headUrl={headUrl} />
            <LoadOlder
                data="entries"
                generation={generation}
                end={t('No older results.')}
                label={searchedTo === null ? undefined : t('Search older entries')}
                seek={{ found: entries.data.length, cursor: scrollProps?.entries?.nextPage }}
            >
                {found
                    ? children
                    : searchedTo === null && (
                          <Panel>
                              <p className="text-sm wrap-anywhere text-muted-foreground">
                                  {headUrl ? t('No older results.') : (nothing ?? t('Nothing matched ":keyword".', { keyword }))}
                              </p>
                          </Panel>
                      )}
                {/* Always mounted, so a reader who presses for older entries and gets none hears how far the search has come. */}
                <p role="status" className={searchedTo === null ? 'sr-only' : 'pt-4 text-center text-sm text-muted-foreground'}>
                    {searchedTo !== null &&
                        (found
                            ? t('Searched back to :date.', { date: date.civilDate(searchedTo) })
                            : t('Nothing found back to :date.', { date: date.civilDate(searchedTo) }))}
                </p>
                {!found && !headUrl && foundIn}
                {!found && !headUrl && elsewhere !== undefined && <p className="pt-4 text-center text-sm text-balance text-muted-foreground">{elsewhere}</p>}
            </LoadOlder>
        </>
    );
}
