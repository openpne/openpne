import { usePage } from '@inertiajs/react';
import { Globe } from 'lucide-react';
import { type CSSProperties, type ReactNode, useState } from 'react';
import { ICON_SIDE, PHONE_ICON_SIDE } from '@/admin/look-pictures';
import { useT } from '@/lib/i18n';
import { computeInitial, pickReadableTextColor } from '@/lib/identity-mark';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** The icon where members meet it, as docs/internals/site-icon.md says each is made. */
export function IconLooks({ picture, color, inTab, ground = '#ffffff' }: { picture: string | null; color: string; inTab: boolean; /** What App\Files\AppIcon lays a picture on. */ ground?: string }) {
    const t = useT();
    const { name } = usePage<PageProps>().props;
    const [measured, setMeasured] = useState<{ url: string; side: number } | null>(null);
    const side = picture !== null && measured?.url === picture ? measured.side : ICON_SIDE;
    const brand = { '--site-color': color } as CSSProperties;
    const letter = (className: string, shown = true) => (
        <span style={brand} className={cn('flex shrink-0 items-center justify-center bg-(--site-color) font-bold leading-none', pickReadableTextColor(color), className)}>
            {shown && computeInitial(name)}
        </span>
    );
    const onPhone = (asked: number, className: string, letterClass: string, inner = 'size-full') =>
        picture && side >= asked ? (
            <span className={cn('flex shrink-0 items-center justify-center overflow-hidden bg-(--ground)', className)}>
                <img src={picture} alt="" className={inner} />
            </span>
        ) : (
            // The server puts no letter on the icon that stands in for a picture too small.
            letter(cn(className, letterClass), picture === null)
        );
    const tabIcon = picture ? (
        <img src={picture} alt="" className="size-4 shrink-0" />
    ) : inTab ? (
        letter('size-4 rounded-sm text-3xs')
    ) : (
        <Globe className="size-4 shrink-0" />
    );

    return (
        <div className="space-y-2">
            {side < ICON_SIDE && (
                <p role="status" className="text-xs text-destructive">
                    {t('This picture is small, so some places show a plain square instead. Choose one of 512×512 or larger.')}
                </p>
            )}
            <div aria-hidden style={{ '--ground': ground } as CSSProperties} className="grid grid-cols-2 gap-3 rounded-field border border-border bg-muted p-3 text-xs">
                {/* Drawn at its own size, which is what is measured. */}
                {picture && (
                    <img src={picture} alt="" hidden onLoad={({ currentTarget: { naturalWidth, naturalHeight } }) => setMeasured({ url: picture, side: Math.min(naturalWidth, naturalHeight) })} />
                )}
                <Place name={t('Browser tab')}>
                    <Tab strip="#ffffff" text="#202124" name={name}>
                        {tabIcon}
                    </Tab>
                </Place>
                <Place name={t('Browser tab (dark)')}>
                    <Tab strip="#202124" text="#ffffff" name={name}>
                        {tabIcon}
                    </Tab>
                </Place>
                <Place name="iPhone">{onPhone(180, 'size-14 rounded-2xl', 'text-2xl')}</Place>
                {/* Android sets an icon that does not say it fills the circle on white, smaller. */}
                <Place name="Android">{onPhone(PHONE_ICON_SIDE, 'size-14 rounded-full', 'text-2xl', 'size-9')}</Place>
                <div className="col-span-2">
                    <Place name={t('Push notification')}>
                        <span className="flex w-full min-w-0 items-center gap-3 rounded-xl bg-card p-2">
                            {onPhone(PHONE_ICON_SIDE, 'size-9 rounded-md', 'text-base')}
                            <span className="truncate font-bold">{name}</span>
                        </span>
                    </Place>
                </div>
            </div>
        </div>
    );
}

function Tab({ strip, text, name, children }: { strip: string; text: string; name: string; children: ReactNode }) {
    return (
        <span
            style={{ '--strip': strip, '--on-strip': text } as CSSProperties}
            className="flex h-8 w-full min-w-0 items-center gap-2 rounded-t-lg bg-(--strip) px-2 text-(--on-strip)"
        >
            {children}
            <span className="truncate">{name}</span>
        </span>
    );
}

function Place({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col items-center gap-1">
            {children}
            <span className="text-muted-foreground">{name}</span>
        </div>
    );
}
