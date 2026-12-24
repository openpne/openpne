import { useEffect, useState } from 'react';
import { useShrunkPick } from '@/components/images-field';
import { SingleImageInput } from '@/components/single-image-input';
import { Field } from '@/components/ui/field';
import { useT } from '@/lib/i18n';

interface Props {
    help?: string;
    error?: string;
    required: boolean;
    value: File | null;
    onChange: (file: File | null) => void;
}

/** The one picture of an item. The form shows it itself, by `usePicture()`. */
export function PictureField({ help, error, required, value, onChange }: Props) {
    const t = useT();
    const picked = useShrunkPick(value, onChange);

    return (
        <Field label={t('Image')} htmlFor="image" help={help} error={error} required={required}>
            <SingleImageInput id="image" picked={picked} />
        </Field>
    );
}

/** The address of the picture just chosen, or else of the one the site has. */
export function usePicture(chosen: File | null | undefined, saved: string | null): string | null {
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        if (!chosen) {
            return;
        }
        const made = URL.createObjectURL(chosen);
        setUrl(made);

        return () => {
            URL.revokeObjectURL(made);
            setUrl(null);
        };
    }, [chosen]);

    return url ?? saved;
}
