import { router, useForm } from '@inertiajs/react';
import { Ellipsis, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { DataList, type Column, type ListProps } from '@/admin/components/data-list';
import { ScreenHead, type ScreenProps } from '@/admin/components/screen-head';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';

/** App\Admin\Files\FileList::row() */
interface FileRow {
    id: number;
    name: string;
    key: string;
    picture: string | null;
    downloadUrl: string;
    publicUrl: string | null;
    owner: string | null;
    type: string | null;
    size: string;
    createdAt: string | null;
    /** What a delete takes with the file. */
    takes: string | null;
}

/** App\Admin\Files\FileListScreen::toProps() */
interface Props extends ScreenProps {
    list: ListProps<FileRow>;
    maxChosen: number;
    uploadTypes: string;
}

export default function FilesPage({ title, note, links, url, list, maxChosen, uploadTypes }: Props) {
    const t = useT();
    const [uploading, setUploading] = useState(false);

    const columns: Column<FileRow>[] = [
        { key: 'picture', label: t('Thumbnail'), phone: 'plain', cell: (row) => row.picture && <Thumbnail url={row.picture} name={row.name} /> },
        {
            key: 'name',
            label: t('File Name'),
            phone: 'title',
            cell: (row) => <span className="line-clamp-2 min-w-24 [overflow-wrap:anywhere]">{row.name}</span>,
        },
        { key: 'owner', label: t('Used in'), cell: (row) => row.owner },
        { key: 'type', label: t('Type'), nowrap: true, cell: (row) => row.type },
        { key: 'byte_size', label: t('Filesize'), sortable: true, nowrap: true, cell: (row) => row.size },
        { key: 'created_at', label: t('Created At'), sortable: true, nowrap: true, cell: (row) => row.createdAt },
        { key: 'key', label: t('Name in the URL'), optional: true, cell: (row) => <span className="[overflow-wrap:anywhere]">{row.key}</span> },
        { key: 'id', label: 'ID', optional: true, cell: (row) => row.id },
    ];

    return (
        <>
            <ScreenHead title={title} note={note} links={links}>
                <Button variant="outline" size="sm" onClick={() => setUploading(true)}>
                    <Upload className="size-4" aria-hidden />
                    {t('Upload image')}
                </Button>
            </ScreenHead>
            <DataList
                name="files"
                title={title}
                list={list}
                columns={columns}
                searchLabel={t('File name or ID')}
                rowLabel={(row) => row.name}
                rowActions={(row, leave) => <RowMenu row={row} url={url} onDeleted={leave} />}
                maxChosen={maxChosen}
                bulkActions={(ids, clear) => <DeleteChosen ids={ids} url={url} onDeleted={clear} />}
            />
            {uploading && <UploadDialog url={url} types={uploadTypes} onClose={() => setUploading(false)} />}
        </>
    );
}

const Thumbnail = ({ url, name }: { url: string; name: string }) => (
    <a href={url} className="inline-block rounded-md focus-visible:outline-2 focus-visible:outline-ring">
        <img src={url} alt={name} loading="lazy" decoding="async" className="size-12 rounded-md bg-muted object-cover" />
    </a>
);

/** From the top of the list, where the page says what came of it. */
const remove = (url: string, ids: number[], onSuccess: () => void) => router.post(`${url}/delete`, { ids }, { onSuccess });

function RowMenu({ row, url, onDeleted }: { row: FileRow; url: string; onDeleted: () => void }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);
    const { publicUrl } = row;

    const press = async () => {
        const description = [row.takes, t('It is gone from every page that shows it. This cannot be undone.')].filter(Boolean).join('\n');
        if (
            await confirm({
                title: t('Delete :name?', { name: row.name }),
                description,
                confirmLabel: t('Delete'),
                danger: true,
                whole: true,
                opener: trigger.current,
            })
        ) {
            remove(url, [row.id], onDeleted);
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button ref={trigger} variant="ghost" size="icon" aria-label={t('Operations on :name', { name: row.name })}>
                    <Ellipsis className="size-5" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {publicUrl && (
                    <DropdownMenuItem asChild>
                        <a href={publicUrl}>{t('Open the public URL')}</a>
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem asChild>
                    <a href={row.downloadUrl}>{t('Download')}</a>
                </DropdownMenuItem>
                <DropdownMenuItem variant="destructive" onSelect={() => void press()}>
                    {t('Delete')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function DeleteChosen({ ids, url, onDeleted }: { ids: number[]; url: string; onDeleted: () => void }) {
    const t = useT();
    const confirm = useConfirm();
    const trigger = useRef<HTMLButtonElement>(null);

    const press = async () => {
        const description = [
            t(':count selected', { count: ids.length }),
            t('They are gone from every page that shows them. This cannot be undone.'),
            t('A reaction or a sticker goes with its picture.'),
        ].join('\n');
        const question = { title: t('Delete the selected files?'), description, confirmLabel: t('Delete') };
        if (await confirm({ ...question, danger: true, whole: true, opener: trigger.current })) {
            remove(url, ids, onDeleted);
        }
    };

    return (
        <Button ref={trigger} variant="destructive" size="sm" onClick={() => void press()}>
            {t('Delete the selected files')}
        </Button>
    );
}

function UploadDialog({ url, types, onClose }: { url: string; types: string; onClose: () => void }) {
    const t = useT();
    const form = useForm<{ image: File | null }>({ image: null });

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent closeLabel={t('Close')}>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section" className="mr-8">
                        {t('Upload image')}
                    </Heading>
                </DialogTitle>
                <DialogDescription asChild>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t('Upload a public image to embed in custom HTML/CSS. The upload returns a login-free URL.')}
                    </p>
                </DialogDescription>
                <form
                    className="mt-4 space-y-4 text-sm"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!form.processing) {
                            form.post(`${url}/upload`, { preserveScroll: 'errors', onSuccess: onClose });
                        }
                    }}
                >
                    <input
                        type="file"
                        aria-label={t('Image')}
                        accept={types}
                        required
                        aria-invalid={form.errors.image !== undefined}
                        aria-describedby={form.errors.image && 'image-error'}
                        className="block w-full rounded-md text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-2 file:text-secondary-foreground"
                        onChange={(event) => form.setData('image', event.target.files?.[0] ?? null)}
                    />
                    {form.errors.image && (
                        <p id="image-error" role="alert" className="text-destructive">
                            {form.errors.image}
                        </p>
                    )}
                    <Button type="submit" loading={form.processing}>
                        {t('Upload')}
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}
