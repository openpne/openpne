import { router } from '@inertiajs/react';
import { useState } from 'react';
import { foundPlace } from '@/admin/found-place';
import { cn } from '@/lib/utils';
import SettingsPage, { type SettingsProps } from '@/admin/pages/settings';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { RadioCardGroup } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { RadioCard } from '@/components/ui/radio-card';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** App\Admin\Settings\Screens\SnsBaseSettings::extraProps(). */
interface SurfaceMode {
    name: string;
    label: string;
    url: string;
    stored: string | null;
    current: string;
    /** `notes` say what switching to it does, and are empty for the current one. */
    modes: { value: string; label: string; description: string; notes: string[] }[];
}

export default function BaseSettingsPage({ surfaceMode, ...settings }: SettingsProps & { surfaceMode: SurfaceMode }) {
    return (
        <SettingsPage {...settings}>
            <SurfaceModePanel {...surfaceMode} />
        </SettingsPage>
    );
}

function SurfaceModePanel(props: SurfaceMode) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const current = props.modes.find((mode) => mode.value === props.current);

    return (
        <Panel>
            <div id={props.name} className={cn('space-y-4', foundPlace)}>
                <div className="space-y-1">
                    <Heading as="h2" variant="section">
                        {props.label}
                    </Heading>
                    <p className="text-sm">{current?.label}</p>
                    <p className="text-sm text-muted-foreground">{current?.description}</p>
                </div>
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogTrigger asChild>
                        <Button variant="outline">{t('Change surface mode')}</Button>
                    </DialogTrigger>
                    <DialogContent
                        closeLabel={t('Close')}
                        aria-describedby={undefined}
                        className="top-4 max-h-[calc(100dvh-2rem)] max-w-xl overflow-y-auto sm:top-1/2"
                    >
                        <SwitchForm {...props} onDone={() => setOpen(false)} />
                    </DialogContent>
                </Dialog>
            </div>
        </Panel>
    );
}

function SwitchForm({ label, url, stored, current, modes, onDone }: SurfaceMode & { onDone: () => void }) {
    const t = useT();
    const [chosen, setChosen] = useState(current);
    const [error, setError] = useState<string>();
    const [sending, setSending] = useState(false);
    const notes = modes.find((mode) => mode.value === chosen)?.notes ?? [];

    return (
        <form
            className="space-y-4"
            onSubmit={(event) => {
                event.preventDefault();
                // Sent with what this dialog showed, so that a switch made elsewhere meanwhile is not undone unseen.
                router.put(
                    url,
                    { mode: chosen, stored, current },
                    {
                        preserveScroll: 'errors',
                        onStart: () => setSending(true),
                        onError: (errors) => setError(Object.values(errors)[0]),
                        onSuccess: onDone,
                        onFinish: () => setSending(false),
                    },
                );
            }}
        >
            <DialogTitle asChild>
                <Heading as="h2" variant="section" className="mr-10">
                    {t('Change surface mode')}
                </Heading>
            </DialogTitle>
            <RadioCardGroup legend={label} error={error}>
                {modes.map((mode) => (
                    <RadioCard
                        key={mode.value}
                        name="surface_mode"
                        value={mode.value}
                        label={mode.value === current ? t('Current: :mode', { mode: mode.label }) : mode.label}
                        description={mode.description}
                        checked={chosen === mode.value}
                        onChange={() => setChosen(mode.value)}
                    />
                ))}
            </RadioCardGroup>
            <div aria-live="polite">
                {notes.length > 0 && (
                    <div className="space-y-1 text-sm">
                        <p>{t('If you switch:')}</p>
                        <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                            {notes.map((note) => (
                                <li key={note}>{note}</li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
            <Button type="submit" loading={sending} disabled={chosen === current}>
                {t('Switch')}
            </Button>
        </form>
    );
}
