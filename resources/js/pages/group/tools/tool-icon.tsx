import { Backpack, Calculator, ListChecks, PackageOpen, Paintbrush, Dices, ShoppingCart, Trophy, type LucideIcon } from 'lucide-react';
import { CONTENT_KINDS } from '@/lib/content-kinds';

const ICONS: Record<string, LucideIcon> = { duty: ListChecks, split: Calculator, shopping: ShoppingCart, bring: Backpack, lending: PackageOpen, league: Trophy, draw: Paintbrush, story: Dices };

/** By the shipped one it began as; one made from nothing has the icon of them all. */
export function ToolIcon({ sample }: { sample: string | null }) {
    const Icon = ICONS[sample ?? ''] ?? CONTENT_KINDS.tool.icon;

    return (
        <span className="flex size-10 shrink-0 items-center justify-center rounded-field bg-muted text-muted-foreground">
            <Icon className="size-5" aria-hidden />
        </span>
    );
}
