import { RadioCard } from '@/components/ui/radio-card';
import { useT } from '@/lib/i18n';

export type TextFormat = 'markdown' | 'html';

/** App\Support\OperatorText::html(). */
export interface HtmlOffer {
    offered: boolean;
    /** What becomes of a text written as HTML. */
    help: string;
}

/** How an administrator's text is written, above the text itself. Nothing where there is no choice. */
export function FormatChoice({ name, legend, html, value, onChange }: { name: string; legend: string; html: HtmlOffer; value: TextFormat; onChange: (format: TextFormat) => void }) {
    const t = useT();
    if (!html.offered && value === 'markdown') {
        return null;
    }

    return (
        <fieldset className="grid grid-cols-2 gap-2">
            <legend className="sr-only">{legend}</legend>
            {(['markdown', 'html'] as const).map((format) => (
                <RadioCard
                    key={format}
                    name={name}
                    label={format === 'html' ? t('HTML') : t('Markdown')}
                    checked={value === format}
                    onChange={() => onChange(format)}
                />
            ))}
        </fieldset>
    );
}
