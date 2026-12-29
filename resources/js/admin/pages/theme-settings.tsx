import { useState, type CSSProperties } from 'react';
import { SaveBar } from '@/admin/components/save-bar';
import { foundPlace } from '@/admin/found-place';
import { cn } from '@/lib/utils';
import { ScreenHead } from '@/admin/components/screen-head';
import { SettingControl, type SettingValue } from '@/admin/components/setting-control';
import { Toggle } from '@/admin/components/toggle';
import type { SettingsProps } from '@/admin/pages/settings';
import { useSettingsForm } from '@/admin/use-settings-form';
import { useShrunkPick } from '@/components/images-field';
import { SingleImageInput } from '@/components/single-image-input';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

const LOGO = 'classic_logo_file';
const REMOVE = 'remove_classic_logo';

/** App\Admin\Settings\Screens\ThemeSettings */
interface Props extends SettingsProps {
    logo: {
        label: string;
        stored: boolean;
        headers: { theme: string; frames: { label: string | null; title: string; height: number; html: string }[] }[];
    };
}

export default function ThemeSettingsPage({ title, url, back, note, links, sections, logo }: Props) {
    const t = useT();
    const field = sections[0]!.fields[0]!;
    const form = useSettingsForm(url, { [field.name]: field.value, [LOGO]: null, [REMOVE]: false });
    const picked = form.valueOf(LOGO) as File | null;
    const theme = form.valueOf(field.name);

    return (
        <div className="max-w-3xl space-y-4">
            <ScreenHead title={title} back={back} note={note} links={links} />
            <form className="space-y-4" {...form.props}>
                <Panel>
                    <SettingControl
                        field={field}
                        value={theme as SettingValue}
                        error={form.errors[field.name]}
                        onChange={(value) => form.change(field.name, value)}
                    />
                </Panel>
                <Panel>
                    <div id={LOGO} className={cn('space-y-6', foundPlace)}>
                        <div className="space-y-1">
                            <Heading as="h2" variant="section">
                                {logo.label}
                            </Heading>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Shown in the header of the member screens. The default skin fits it into its 100×80 logo slot; a theme shows it beside the site name, cropped to a square.',
                                )}
                            </p>
                        </div>
                        <div className="space-y-2">
                            {logo.headers
                                .find((header) => header.theme === theme)
                                ?.frames.map((frame) => (
                                    <div key={frame.title} className="space-y-1">
                                        {frame.label && <p className="text-sm">{frame.label}</p>}
                                        <iframe
                                            sandbox=""
                                            tabIndex={-1}
                                            title={frame.title}
                                            srcDoc={frame.html}
                                            className="block h-(--header) w-full"
                                            style={{ '--header': `${frame.height}px` } as CSSProperties}
                                        />
                                    </div>
                                ))}
                        </div>
                        <LogoField
                            help={logo.stored ? t('Upload a new image to replace the current one.') : undefined}
                            error={form.errors[LOGO]}
                            file={picked}
                            onPick={(file) => form.change(LOGO, file)}
                        />
                        {logo.stored && (
                            <Toggle
                                label={t('Remove the current logo')}
                                on={form.valueOf(REMOVE) === true}
                                disabled={picked !== null}
                                onChange={(on) => form.change(REMOVE, on)}
                            />
                        )}
                    </div>
                </Panel>
                <SaveBar unsaved={form.unsaved} saving={form.saving} />
            </form>
        </div>
    );
}

interface LogoFieldProps {
    help?: string;
    error?: string;
    file: File | null;
    onPick: (file: File | null) => void;
}

function LogoField({ help, error, file, onPick }: LogoFieldProps) {
    const t = useT();
    const picked = useShrunkPick(file, onPick);
    const emptied = useEmptied(file);

    return (
        <Field label={t('Upload a new logo')} htmlFor="classic-logo" help={help} error={error}>
            <SingleImageInput key={emptied} id="classic-logo" picked={picked} />
        </Field>
    );
}

/** Counts how often the file has gone, as after a save: the browser's own field is then to be drawn anew, or it goes on naming it. */
function useEmptied(file: File | null): number {
    const [seen, setSeen] = useState({ file, times: 0 });
    if (seen.file !== file) {
        const next = { file, times: seen.times + (file === null ? 1 : 0) };
        setSeen(next);

        return next.times;
    }

    return seen.times;
}
