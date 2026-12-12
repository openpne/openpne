import { router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { SearchSubmitButton } from '@/components/search-submit-button';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';

/** Searches one group's board; an empty keyword goes back to the plain list at `base`. */
export function BoardSearchForm({ id, base, keyword }: { id: string; base: string; keyword: string }) {
    const t = useT();
    const [input, setInput] = useState(keyword);
    const [searching, setSearching] = useState(false);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const blank = input.replace(/\u3000/g, ' ').trim() === '';
        router.get(blank ? base : `${base}/search`, blank ? {} : { keyword: input }, {
            preserveState: true,
            onStart: () => setSearching(true),
            onFinish: () => setSearching(false),
        });
    };

    return (
        <form onSubmit={submit} role="search">
            <div className="relative">
                <label htmlFor={id} className="sr-only">
                    {t('Keyword')}
                </label>
                <Input
                    id={id}
                    type="search"
                    enterKeyHint="search"
                    placeholder={t('Search by keyword')}
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    variant="search"
                />
                <SearchSubmitButton loading={searching} />
            </div>
        </form>
    );
}
