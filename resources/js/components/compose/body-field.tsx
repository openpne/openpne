import { type ComponentProps, type ComponentType, type CSSProperties, lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { MarkdownPreview } from '@/components/markdown-preview';
import { Field } from '@/components/ui/field';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { composeEditorRowsMinHeight } from './editor-rows';
import {
    applyInputMethod,
    initialEditorMode,
    inputMethodFor,
    needsFormatConfirm,
    type ComposeEditorPreference,
    type ComposeFormat,
    type EditorMode,
    type InputMethod,
    type RecordFormat,
} from './editor-mode';
import { InputMethodBadge, InputMethodMenu } from './input-method-menu';
import { saveComposeEditor } from './save-compose-editor';
import { cn } from '@/lib/utils';

// Module scope + lazy: tiptap and its extensions ship in a separate chunk, loaded the first time any
// compose form opens the rich editor and shared across all of them.
// It may be gone: an update of the site takes the files of the page that is open away. Left to throw, that would empty the
// page with the text in it.
const RichTextEditor = lazy<ComponentType<EditorProps>>(() => import('./rich-text-editor').catch(() => ({ default: EditorMissing })));

type EditorProps = ComponentProps<typeof import('./rich-text-editor').default> & { onMissing: () => void };

function EditorMissing({ onMissing }: EditorProps) {
    useEffect(onMissing, [onMissing]);

    return null;
}

/**
 * The label's row, then the field and what follows it. The row gap is wider than a plain field's because the
 * input-method trigger's touch target overhangs the row by 12px, and anything less lets the control below take
 * taps meant for the trigger. Both branches share it, so switching method moves nothing.
 */
const FIELD_LAYOUT = 'grid grid-cols-[auto_auto_minmax(0,1fr)] gap-x-1 gap-y-3';

interface BodyFieldProps {
    id: string;
    label: string; // pre-translated by the page
    value: string;
    onChange: (body: string) => void;
    error?: string;
    rows?: number;
    required?: boolean;
    /**
     * undefined ⇔ op3 record: the page omitted `format` from its form; renders the OpenPNE 3 note.
     */
    format?: ComposeFormat;
    onFormatChange?: (format: ComposeFormat) => void;
    editorPreference: ComposeEditorPreference;
    /** Read once, to pick the initial state: a later change has no effect. */
    recordFormat?: RecordFormat;
    /** The id of the form's ImagesField, for the formatted editor's own button to it. */
    attachmentsId?: string;
}

/**
 * The body-authoring block shared by the compose forms (docs/internals/body-text.md, "Authoring:
 * the input method").
 */
export function BodyField({
    id,
    label,
    value,
    onChange,
    error,
    rows,
    required,
    format,
    onFormatChange,
    editorPreference,
    recordFormat,
    attachmentsId,
}: BodyFieldProps) {
    const t = useT();
    const confirm = useConfirm();
    // Resolution runs once (useState initializer) and NEVER writes the preference — a mount is not a
    // member choice; only an explicit pick persists.
    const [mode, setMode] = useState<EditorMode>(() => (format === 'plain' ? 'raw' : initialEditorMode(editorPreference, recordFormat)));

    // Set while the place of an editor still loading has the focus, which the editor then takes over.
    const awaited = useRef(false);
    // The raw field stands in for an editor that could not be loaded, and takes over the focus it was to have.
    const [missing, setMissing] = useState(false);
    const onMissing = useCallback(() => {
        setMissing(true);
        setMode('raw');
    }, []);
    const takeOver = useCallback((field: HTMLTextAreaElement | null) => {
        if (field && awaited.current) {
            awaited.current = false;
            field.focus();
            // After the text, where the editor would have put it.
            field.setSelectionRange(field.value.length, field.value.length);
        }
    }, []);

    const errorId = error ? `${id}-error` : undefined;

    // `format === undefined` is the op3 signal: the page omitted the field, so the server preserves
    // the stored format.
    if (format === undefined) {
        return (
            <>
                <Field label={label} htmlFor={id} error={error}>
                    <Textarea id={id} required={required} rows={rows} value={value} onChange={(e) => onChange(e.target.value)} />
                </Field>
                <p className="text-sm text-muted-foreground">{t('This entry keeps its OpenPNE 3 formatting.')}</p>
            </>
        );
    }

    const method = inputMethodFor(mode, format);

    const selectMethod = async (next: InputMethod) => {
        if (next === method) {
            return;
        }
        const applied = applyInputMethod(next);
        if (
            needsFormatConfirm(recordFormat, format, next) &&
            !(await confirm({
                title: t('Change the input method?'),
                description:
                    applied.format === 'markdown'
                        ? t('Symbols like # and * in this entry will start being treated as formatting.')
                        : t('Formatting symbols in this entry will be shown as characters, exactly as typed.'),
            }))
        ) {
            return;
        }
        // The switch never rewrites the form value, so an unedited body still submits unchanged; the
        // conversion is in `format` alone.
        if (applied.format !== format) {
            onFormatChange?.(applied.format);
        }
        setMissing(false);
        setMode(applied.mode);
        saveComposeEditor(next);
    };

    // Field's clone-injection cannot reach the contenteditable through <Suspense>, so the label, the
    // aria-* wiring and the error are rendered by hand in both branches.
    const labelNode = (
        <Label htmlFor={id} className="flex h-5 items-center">
            {label}
        </Label>
    );
    // After the field, though drawn beside the label: Tab goes from the title straight to the text.
    const methodNode = (
        // The trigger's touch target overhangs this fixed-height row; the gap of FIELD_LAYOUT pays for it.
        <div className="col-start-2 row-start-1 flex h-5 items-center gap-1">
            <InputMethodMenu value={method} onSelect={selectMethod} />
            <InputMethodBadge method={method} />
        </div>
    );

    const errorNode = error ? (
        <p id={errorId} role="alert" className="col-span-full text-xs text-destructive">
            {error}
        </p>
    ) : null;

    if (mode === 'rich') {
        return (
            <div className={FIELD_LAYOUT}>
                {labelNode}
                <div className="col-span-full row-start-2 min-w-0">
                    <Suspense
                        fallback={
                            // Same height the editable will open at, off the same line-height, so the lazy
                            // chunk lands without the field jumping.
                            // Takes the focus as the field will, or Enter and Tab from the title would pass it by and
                            // what is typed next would fall on the visibility.
                            <div
                                tabIndex={0}
                                data-field-to-come
                                onFocus={() => {
                                    awaited.current = true;
                                }}
                                onBlur={() => {
                                    awaited.current = false;
                                }}
                                style={rows ? ({ '--rows-min-h': composeEditorRowsMinHeight(rows) } as CSSProperties) : undefined}
                                className={cn(
                                    'flex w-full items-center rounded-field border border-field-border bg-field px-3 py-2 text-base text-muted-foreground focus-visible:border-ring focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring md:text-sm',
                                    rows ? 'min-h-(--rows-min-h)' : 'min-h-24',
                                )}
                            >
                                {t('Loading editor…')}
                            </div>
                        }
                    >
                        {/* Mounted anew on every entry, the raw field having stood in its place: it reads
                            its text once, at mount. */}
                        <RichTextEditor
                            initialMarkdown={value}
                            onChange={onChange}
                            label={label}
                            id={id}
                            rows={rows}
                            attachmentsId={attachmentsId}
                            awaited={awaited}
                            onMissing={onMissing}
                            aria-required={required ? 'true' : undefined}
                            aria-invalid={error ? 'true' : undefined}
                            aria-describedby={errorId}
                        />
                    </Suspense>
                </div>
                {methodNode}
                {errorNode}
            </div>
        );
    }

    return (
        <div className={FIELD_LAYOUT}>
            {labelNode}
            <Textarea
                ref={takeOver}
                id={id}
                required={required}
                rows={rows}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={errorId}
                className="col-span-full row-start-2"
            />
            {methodNode}
            {errorNode}
            {missing && (
                <p role="status" className="col-span-full text-sm text-muted-foreground">
                    {t('The formatting buttons could not be loaded. Your text is kept, and you can go on with Markdown.')}
                </p>
            )}
            <div className="col-span-full min-w-0 empty:hidden">
                <MarkdownPreview body={value} enabled={format === 'markdown'} />
            </div>
        </div>
    );
}
