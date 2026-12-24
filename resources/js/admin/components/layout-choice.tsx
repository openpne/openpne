import { RadioCardGroup } from '@/components/ui/field';
import { useT } from '@/lib/i18n';

interface Props {
    field: { name: string; label: string; help: string | null; options: { value: string; label: string; description?: string }[] };
    value: string;
    error?: string;
    onChange: (value: string) => void;
}

/** One of the Classic page layouts, each drawn as the zones it has. */
export function LayoutChoice({ field, value, error, onChange }: Props) {
    return (
        <div className="space-y-2">
            <p className="text-sm" aria-hidden>
                {field.label}
            </p>
            <RadioCardGroup legend={field.label} description={field.help} error={error}>
                <div className="grid grid-cols-3 gap-2 sm:gap-3">
                    {field.options.map((option) => (
                        <label
                            key={option.value}
                            className="flex cursor-pointer flex-col items-center gap-2 rounded-field border border-input p-2 text-center text-sm transition-colors hover:border-selected/50 has-[:checked]:border-selected has-[:checked]:ring-1 has-[:checked]:ring-selected has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring sm:p-3"
                        >
                            <Wireframe layout={option.value} />
                            <span className="flex items-center gap-1.5 max-sm:flex-col">
                                <input
                                    type="radio"
                                    className="size-4 shrink-0 accent-selected outline-none"
                                    name={field.name}
                                    value={option.value}
                                    checked={value === option.value}
                                    onChange={() => onChange(option.value)}
                                />
                                {option.label}
                            </span>
                            <span className="text-xs text-muted-foreground">{option.description}</span>
                        </label>
                    ))}
                </div>
            </RadioCardGroup>
        </div>
    );
}

type Pane = [x: number, y: number, width: number, height: number, label: string];

/** The zones of App\Gadgets\GadgetLayout::LAYOUTS, in a box of 240 by 200. */
const PANES: Record<string, Pane[]> = {
    layoutA: [
        [14, 14, 212, 34, 'Top'],
        [14, 58, 64, 92, 'Side menu'],
        [86, 58, 140, 92, 'Main area'],
        [14, 160, 212, 28, 'Bottom'],
    ],
    layoutB: [
        [14, 14, 64, 136, 'Side menu'],
        [86, 14, 140, 136, 'Main area'],
        [14, 160, 212, 28, 'Bottom'],
    ],
    layoutC: [
        [14, 14, 212, 136, 'Main area'],
        [14, 160, 212, 28, 'Bottom'],
    ],
};

function Wireframe({ layout }: { layout: string }) {
    const t = useT();

    return (
        <svg viewBox="0 0 240 200" aria-hidden className="w-full max-w-36 text-muted-foreground">
            <rect x="2" y="2" width="236" height="196" rx="3" fill="currentColor" fillOpacity="0.04" stroke="currentColor" strokeOpacity="0.35" />
            {PANES[layout]?.map(([x, y, width, height, label]) => (
                <g key={label}>
                    <rect x={x} y={y} width={width} height={height} rx="2" fill="currentColor" fillOpacity="0.13" stroke="currentColor" strokeOpacity="0.55" />
                    <text
                        x={x + width / 2}
                        y={y + height / 2}
                        textAnchor="middle"
                        dominantBaseline="middle"
                        fill="currentColor"
                        fontSize="11"
                        // The Japanese word is wider than the side column, and would run over its neighbour.
                        {...(width < 80 && { textLength: width - 8, lengthAdjust: 'spacingAndGlyphs' as const })}
                    >
                        {t(label)}
                    </text>
                </g>
            ))}
        </svg>
    );
}
