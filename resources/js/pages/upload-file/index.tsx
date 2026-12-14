import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { useShrunkPick } from '@/components/images-field';
import { Pagination } from '@/components/pagination';
import { SingleImageInput } from '@/components/single-image-input';
import { Button } from '@/components/ui/button';
import { dangerActionClass } from '@/components/ui/danger-link';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { List, ListRow, Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { sizeLabel } from '@/lib/image-picks';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

interface BoxFile {
    id: number;
    name: string;
    size: number;
    createdAt: string | null;
    url: string;
}

type Props = PageProps & {
    files: { data: BoxFile[]; meta: { currentPage: number; lastPage: number; perPage: number; total: number } };
    uploaded: number | null;
};

export default function UploadFileIndex() {
    const t = useT();
    const { files, uploaded } = usePage<Props>().props;
    const upload = useForm<{ file: File | null }>({ file: null });
    const picked = useShrunkPick(upload.data.file, (file) => upload.setData('file', file));

    return (
        <>
            <Head title={t('Files')} />

            <Panel title={t('Upload a file')} bodyClassName="space-y-3">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        const form = e.currentTarget;
                        upload.post('/files', {
                            forceFormData: true,
                            onSuccess: () => {
                                upload.reset();
                                // The browser owns a file input's value, so the name it shows outlives the form state.
                                form.reset();
                            },
                        });
                    }}
                    className="space-y-3"
                >
                    <Field label={t('File')} htmlFor="upload_file" error={upload.errors.file}>
                        <SingleImageInput id="upload_file" name="file" picked={picked} pictures={false} required />
                    </Field>
                    <Button type="submit" loading={upload.processing}>
                        {t('Upload')}
                    </Button>
                </form>
                <p className="text-sm text-muted-foreground">
                    {t("Paste the URL into a post to share the file. Any signed-in member who has the URL can open it.")}
                </p>
            </Panel>

            <div className="space-y-2">
                <Panel flush title={t('Files')}>
                    {files.data.length === 0 ? (
                        <p className="px-4 py-4 text-sm text-muted-foreground sm:px-5">{t('No files yet.')}</p>
                    ) : (
                        <List>
                            {files.data.map((file) => (
                                <FileRow key={file.id} file={file} highlighted={file.id === uploaded} />
                            ))}
                        </List>
                    )}
                </Panel>
                {files.data.length > 0 && <Pagination meta={files.meta} />}
            </div>
        </>
    );
}

const ACK_MS = 1500;

function FileRow({ file, highlighted }: { file: BoxFile; highlighted: boolean }) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [ack, setAck] = useState<'copied' | 'failed' | null>(null);
    const [deleting, setDeleting] = useState(false);
    const timer = useRef<number | null>(null);
    const canCopy = typeof navigator !== 'undefined' && typeof navigator.clipboard?.writeText === 'function';

    useEffect(
        () => () => {
            if (timer.current !== null) {
                window.clearTimeout(timer.current);
            }
        },
        [],
    );

    const answer = (outcome: 'copied' | 'failed') => {
        setAck(outcome);
        if (timer.current !== null) {
            window.clearTimeout(timer.current);
        }
        timer.current = window.setTimeout(() => setAck(null), ACK_MS);
    };

    async function remove() {
        const ok = await confirm({
            title: t('Delete :name?', { name: file.name }),
            description: t('Links to it will stop working.'),
            confirmLabel: t('Delete'),
            danger: true,
        });
        if (!ok) {
            return;
        }
        router.delete(`/files/${file.id}`, {
            preserveScroll: true,
            onStart: () => setDeleting(true),
            onFinish: () => setDeleting(false),
        });
    }

    return (
        <ListRow>
            <div className="flex min-w-0 flex-1 flex-col gap-2">
            <div className="flex min-w-0 items-baseline justify-between gap-3">
                <span className="min-w-0 truncate text-foreground">{file.name}</span>
                <span className="shrink-0 text-xs text-muted-foreground">
                    {highlighted && <span className="text-foreground">{t('Just uploaded')} · </span>}
                    {sizeLabel(file.size)}
                    {file.createdAt && <> · {absolute(file.createdAt)}</>}
                </span>
            </div>
            <div className="flex items-center gap-2">
                <Input
                    variant="readonly"
                    readOnly
                    value={file.url}
                    aria-label={t('URL of :name', { name: file.name })}
                    onFocus={(e) => e.currentTarget.select()}
                />
                {canCopy && (
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => void navigator.clipboard.writeText(file.url).then(() => answer('copied'), () => answer('failed'))}
                    >
                        {ack === 'copied' ? <Check className="size-4 text-success" aria-hidden /> : ack === 'failed' ? <X className="size-4 text-destructive" aria-hidden /> : <Copy className="size-4" aria-hidden />}
                        {t('Copy URL')}
                    </Button>
                )}
                <span aria-live="polite" className="sr-only">
                    {ack === 'copied' ? t('URL copied.') : ack === 'failed' ? t('The URL could not be copied.') : null}
                </span>
            </div>
            <div>
                <button
                    type="button"
                    onClick={() => void remove()}
                    disabled={deleting}
                    aria-label={t('Delete :name', { name: file.name })}
                    className={cn(dangerActionClass, 'text-sm disabled:opacity-50')}
                >
                    {t('Delete')}
                </button>
            </div>
            </div>
        </ListRow>
    );
}
