import { Link, useForm } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useRef, type ReactNode } from 'react';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useDelete } from '@/admin/pages/items';
import { useSaveKey } from '@/admin/use-save-key';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

type Values = Record<string, string | number | boolean | File | null | (string | number)[] | Record<string, string | number>[]>;

/** App\Admin\Items\ItemsScreen::pageProps() */
export interface ItemFormProps<V> extends ScreenProps {
    list: { label: string; url: string };
    saveUrl: string;
    isNew: boolean;
    itemName: string;
    deletable: boolean;
    deleteNote: string | null;
    values: V;
}

/** The values of an item's form. Of one that is there already only what was changed is sent, so what another administrator has set since stays. */
export function useItemForm<V extends object>({ values, isNew, saveUrl }: ItemFormProps<V>) {
    const form = useForm<Values>({});
    const current = { ...values, ...form.data } as V;
    useUnsavedGuard(Object.keys(form.data).length > 0);

    // On what the form holds by then: a picture is set a second time once it has been made smaller.
    const change = (changes: Partial<V>) =>
        form.setData((data: Values) => {
            const next: Values = { ...data, ...(changes as Values) };
            for (const name of Object.keys(changes)) {
                if (next[name] === (values as Values)[name]) {
                    delete next[name];
                }
            }

            return next;
        });

    return {
        values: current,
        errors: form.errors as Partial<Record<string, string>>,
        saving: form.processing,
        change,
        /** For one field: `<Input {...field('uri')} />`. */
        field: <Name extends keyof V & string>(name: Name) => ({
            value: current[name] as string,
            onChange: (event: { target: { value: string } }) => change({ [name]: event.target.value } as unknown as Partial<V>),
        }),
        /** For a change that takes others with it. */
        replace: (next: (changes: Values) => Values) => form.setData(next),
        save: () => {
            if (!form.processing) {
                form.transform((data) => (isNew ? { ...(values as Values), ...data } : data));
                form.post(saveUrl, { preserveScroll: 'errors', onSuccess: () => form.setData({}) });
            }
        },
    };
}

/** What the forms share around their fields: the way back to the list, the save and the delete. */
export function ItemForm({
    page,
    form,
    children,
}: {
    page: ItemFormProps<unknown>;
    form: { saving: boolean; save: () => void };
    children: ReactNode;
}) {
    const t = useT();
    const formRef = useRef<HTMLFormElement>(null);
    const deleteButton = useRef<HTMLButtonElement>(null);
    const askDelete = useDelete();
    useSaveKey(formRef);

    return (
        <div className="max-w-3xl space-y-4">
            <div>
                <Link
                    href={page.list.url}
                    className="-ml-1 inline-flex min-h-10 items-center gap-1 text-sm text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring"
                >
                    <ChevronLeft className="size-4" aria-hidden />
                    {page.list.label}
                </Link>
                <ScreenHead title={page.title} note={page.note} links={page.links} />
            </div>
            <form
                ref={formRef}
                noValidate
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.save();
                }}
            >
                {children}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button type="submit" loading={form.saving}>
                        {page.isNew ? t('Add') : t('Save')}
                    </Button>
                    {page.deletable && (
                        <Button
                            ref={deleteButton}
                            type="button"
                            variant="destructive"
                            onClick={() =>
                                void askDelete({ name: page.itemName, note: page.deleteNote, url: page.saveUrl, opener: deleteButton.current })
                            }
                        >
                            {t('Delete')}
                        </Button>
                    )}
                </div>
            </form>
        </div>
    );
}
