import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';

type Key = 'password' | 'password_confirmation';

export function NewPasswordFields({ data, setData, error, autoFocus = false }: { data: Record<Key, string>; setData: (key: Key, value: string) => void; error?: string; autoFocus?: boolean }) {
    const t = useT();

    return (
        <>
            <Field label={t('New password')} htmlFor="password" error={error}>
                <Input id="password" type="password" autoComplete="new-password" autoFocus={autoFocus} required value={data.password} onChange={(e) => setData('password', e.target.value)} />
            </Field>
            <Field label={t('New password (confirm)')} htmlFor="password_confirmation">
                <Input id="password_confirmation" type="password" autoComplete="new-password" required value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} />
            </Field>
        </>
    );
}
