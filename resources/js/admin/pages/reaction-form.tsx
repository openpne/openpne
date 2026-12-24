import { useEffect, useRef, type ReactNode } from 'react';
import { ItemForm, useItemForm, type ItemFormProps } from '@/admin/components/item-form';
import { PictureField, usePicture } from '@/admin/components/picture-field';
import { Toggle } from '@/admin/components/toggle';
import { ReactionFace } from '@/components/reactions/reaction-face';
import { Button } from '@/components/ui/button';
import { Field, RadioCardGroup } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { RadioPill } from '@/components/ui/radio-pill';
import { Select } from '@/components/ui/select';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { playEffect, reducedMotion, type ReactionEffect } from '@/lib/reactions/effects';
import type { ReactionFace as Face } from '@/lib/reactions/types';
import { cn } from '@/lib/utils';

type Kind = 'emoji' | 'word' | 'picture';

interface Values {
    kind?: Kind;
    name?: string;
    color?: string;
    image?: File | null;
    effect: ReactionEffect;
    is_enabled: boolean;
}

/** App\Admin\Items\SiteReactions */
interface Props extends ItemFormProps<Values> {
    kind: Kind | null;
    emoji: string | null;
    picture: string | null;
    wordLength: number;
    colors: { value: string; label: string; color: string; textColor: string }[];
    effects: { value: ReactionEffect; label: string }[];
}

export default function ReactionFormPage(props: Props) {
    const t = useT();
    const form = useItemForm(props);
    const kind = props.kind ?? form.values.kind;
    const picture = usePicture(form.values.image, props.picture);
    const color = props.colors.find((one) => one.value === form.values.color);
    const name = (form.values.name ?? '').trim();
    const face: Face | null =
        kind === 'emoji' || (kind === 'picture' && !picture)
            ? null
            : {
                  name: name || t('Word'),
                  color: color?.color ?? null,
                  textColor: color?.textColor ?? null,
                  imageUrl: kind === 'picture' ? picture : null,
              };

    return (
        <ItemForm page={props} form={form}>
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <Panel>
                    <div className="space-y-6">
                        {props.isNew && (
                            <Choice legend={t('Kind')} error={form.errors.kind}>
                                {(['word', 'picture'] as const).map((value) => (
                                    <RadioPill
                                        key={value}
                                        name="kind"
                                        value={value}
                                        label={value === 'word' ? t('Word') : t('Image')}
                                        checked={kind === value}
                                        onChange={() => form.change({ kind: value })}
                                    />
                                ))}
                            </Choice>
                        )}
                        {kind === 'picture' && (
                            <PictureField
                                help={
                                    props.isNew
                                        ? t(
                                              'A square of about 320 pixels with a clear background works best. It is shown small, so a simple picture reads better. An animated image is shown still.',
                                          )
                                        : t('Upload a new image to replace the current one.')
                                }
                                error={form.errors.image}
                                required={props.isNew}
                                value={form.values.image ?? null}
                                onChange={(image) => form.change({ image })}
                            />
                        )}
                        {kind !== 'emoji' && (
                            <Field
                                label={kind === 'picture' ? t('Name') : t('Word')}
                                help={
                                    kind === 'picture'
                                        ? t('Read out by screen readers, and shown when the pointer rests on the image.')
                                        : t('Up to :max characters.', { max: props.wordLength })
                                }
                                error={form.errors.name}
                                required
                            >
                                <Input {...form.field('name')} />
                            </Field>
                        )}
                        {kind === 'word' && (
                            <Choice legend={t('Color')} error={form.errors.color}>
                                {props.colors.map((one) => (
                                    <RadioPill
                                        key={one.value}
                                        name="color"
                                        value={one.value}
                                        label={
                                            <span className="flex items-center gap-1.5">
                                                <svg viewBox="0 0 14 14" className="size-3.5" aria-hidden>
                                                    <circle cx="7" cy="7" r="7" fill={one.color} />
                                                </svg>
                                                {one.label}
                                            </span>
                                        }
                                        checked={form.values.color === one.value}
                                        onChange={() => form.change({ color: one.value })}
                                    />
                                ))}
                            </Choice>
                        )}
                        <Field
                            label={t('Effect when pressed')}
                            help={t('Only the member who presses it sees the effect.')}
                            error={form.errors.effect}
                            required
                        >
                            <Select {...form.field('effect')}>
                                {props.effects.map((one) => (
                                    <option key={one.value} value={one.value}>
                                        {one.label}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Toggle label={t('Members can choose it')} on={form.values.is_enabled} onChange={(is_enabled) => form.change({ is_enabled })} />
                    </div>
                </Panel>
                <Preview emoji={props.emoji ?? t('Image')} face={face} effect={form.values.effect} />
            </div>
        </ItemForm>
    );
}

const Choice = ({ legend, error, children }: { legend: string; error?: string; children: ReactNode }) => (
    <div className="space-y-2">
        <p className="text-sm" aria-hidden>
            {legend}
        </p>
        <RadioCardGroup legend={legend} error={error}>
            <div className="flex flex-wrap gap-2">{children}</div>
        </RadioCardGroup>
    </div>
);

/** On either ground, whichever mode this administrator uses: members have both. */
function Preview({ emoji, face, effect }: { emoji: string; face: Face | null; effect: ReactionEffect }) {
    const t = useT();
    const first = useRef<HTMLButtonElement>(null);
    const shown = useRef(effect);
    useEffect(() => {
        if (shown.current !== effect && first.current) {
            playEffect(effect, first.current);
        }
        shown.current = effect;
    }, [effect]);
    const drawn = (size: 'chip' | 'picker') => <ReactionFace emoji={emoji} face={face ?? undefined} size={size} />;

    return (
        <Panel>
            <div className="space-y-3">
                <Heading as="h2" variant="minor">
                    {t('Preview')}
                </Heading>
                <div className="grid grid-cols-2 overflow-hidden rounded-field border border-border">
                    {(['Light', 'Dark'] as const).map((mode) => (
                        <div
                            key={mode}
                            className={cn(
                                'flex min-w-0 flex-col items-start gap-3 p-4 text-sm',
                                mode === 'Light' ? 'bg-sample-light text-sample-light-text' : 'bg-sample-dark text-sample-dark-text',
                            )}
                        >
                            <span>{t(mode)}</span>
                            <button
                                type="button"
                                title={t('Try it')}
                                className="inline-flex min-h-10 items-center text-2xl leading-none focus-visible:outline-2 focus-visible:outline-ring"
                                onClick={(event) => playEffect(effect, event.currentTarget)}
                            >
                                {drawn('picker')}
                            </button>
                            <button
                                ref={mode === 'Light' ? first : undefined}
                                type="button"
                                title={t('Try it')}
                                className="inline-flex min-h-8 items-center gap-1 rounded-full border border-current px-2 focus-visible:outline-2 focus-visible:outline-ring"
                                onClick={(event) => playEffect(effect, event.currentTarget)}
                            >
                                {drawn('chip')}
                                <span>3</span>
                            </button>
                        </div>
                    ))}
                </div>
                <p className="text-xs text-muted-foreground">{t('Press one to see the effect.')}</p>
                {reducedMotion() && (
                    <div className="space-y-1 text-sm">
                        <p>{t('This device is set to show less motion, so effects do not play on it.')}</p>
                        <Button type="button" variant="outline" size="sm" onClick={() => first.current && playEffect(effect, first.current, true)}>
                            {t('Play it here anyway')}
                        </Button>
                    </div>
                )}
            </div>
        </Panel>
    );
}
