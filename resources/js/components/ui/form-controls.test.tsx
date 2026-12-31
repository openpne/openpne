import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, describe, expect, test, vi } from 'vitest';
import { Input, inputVariants } from '@/components/ui/input';
import { Select, selectVariants } from '@/components/ui/select';
import { Textarea, textareaVariants } from '@/components/ui/textarea';
import { fakeT } from '@/lib/test-i18n';
import { cn } from '@/lib/utils';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

// The class set each variant stands for, written as the base with its radius plus what a call site
// used to add by hand, compared as a set since cn() may reorder.
const FIELD =
    'flex min-h-11 w-full min-w-0 rounded-field border border-field-border bg-field px-3 py-2 text-base text-foreground shadow-sm transition-colors placeholder:text-muted-foreground focus-visible:border-ring focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 aria-[invalid=true]:border-destructive aria-[invalid=true]:ring-2 aria-[invalid=true]:ring-destructive/30 md:text-sm';
const SELECT =
    'flex min-h-11 w-full rounded-field border border-field-border bg-field px-3 py-2 text-base text-foreground shadow-sm transition-colors focus-visible:border-ring focus-visible:outline-2 focus-visible:outline-ring disabled:cursor-not-allowed disabled:opacity-50 aria-[invalid=true]:border-destructive aria-[invalid=true]:ring-2 aria-[invalid=true]:ring-destructive/30 md:text-sm';
const TEXTAREA =
    'flex min-h-24 w-full rounded-field border border-field-border bg-field px-3 py-2 text-base text-foreground shadow-sm transition-colors placeholder:text-muted-foreground focus-visible:border-ring focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50 aria-[invalid=true]:border-destructive aria-[invalid=true]:ring-2 aria-[invalid=true]:ring-destructive/30 md:text-sm';
const classes = (s: string) => new Set(s.split(/\s+/).filter(Boolean));

describe('each variant renders the class set its call sites used to add by hand', () => {
    test.each([
        ['a search field', cn(FIELD, 'rounded-full pr-11 pointer-coarse:pr-15 pl-5'), cn(inputVariants({ variant: 'search' }))],
        ['a pill field', cn(FIELD, 'rounded-full px-5'), cn(inputVariants({ variant: 'pill' }))],
        ['a read-only field', cn(FIELD, 'bg-muted text-muted-foreground'), cn(inputVariants({ variant: 'readonly' }))],
        ['the default field', FIELD, cn(inputVariants())],
        ['a pill select', cn(SELECT, 'w-auto rounded-full pl-5'), cn(selectVariants({ variant: 'pill' }), 'w-auto')],
        ['a compact select', cn(SELECT, 'min-h-7 w-auto shrink-0 px-2 py-0.5 text-sm shadow-none'), cn(selectVariants({ size: 'compact' }), 'w-auto shrink-0')],
        ['a chat textarea', cn(TEXTAREA, 'max-h-40 min-h-11 resize-none overflow-y-auto rounded-2xl py-2.25 leading-6 placeholder:overflow-hidden placeholder:text-ellipsis placeholder:whitespace-nowrap'), cn(textareaVariants({ variant: 'chat' }), 'max-h-40 min-h-11 resize-none overflow-y-auto')],
        ['the default textarea', TEXTAREA, cn(textareaVariants())],
    ])('%s', (_name, before, after) => {
        expect(classes(after)).toEqual(classes(before));
    });

    // Read off the raw recipe, not cn(): cn() would hide a radius left in a base.
    test('a recipe emits exactly one radius class, from the variant', () => {
        for (const s of [inputVariants(), inputVariants({ variant: 'search' }), selectVariants({ variant: 'pill' }), textareaVariants({ variant: 'chat' })]) {
            expect([...classes(s)].filter((c) => c.startsWith('rounded-'))).toHaveLength(1);
        }
    });
});

// A prop the component does not take out of `...props` lands on the element as an attribute and
// puts no class on it, which the types do not catch.
describe('Input, Select and Textarea turn the variant into classes rather than an attribute', () => {
    test('Input', () => {
        render(<Input variant="search" aria-label="q" />);
        const el = screen.getByRole('textbox', { name: 'q' });
        expect(classes(el.className)).toEqual(classes(cn(inputVariants({ variant: 'search' }))));
        expect(el.hasAttribute('variant')).toBe(false);
    });

    test('Select', () => {
        render(
            <Select variant="pill" size="compact" aria-label="s">
                <option>x</option>
            </Select>,
        );
        const el = screen.getByRole('combobox');
        expect(classes(el.className)).toEqual(classes(cn(selectVariants({ variant: 'pill', size: 'compact' }))));
        expect(el.hasAttribute('variant')).toBe(false);
    });

    test('Textarea', () => {
        render(<Textarea variant="chat" aria-label="t" />);
        const el = screen.getByRole('textbox', { name: 't' });
        expect(classes(el.className)).toEqual(classes(cn(textareaVariants({ variant: 'chat' }))));
        expect(el.hasAttribute('variant')).toBe(false);
    });
});

// No engine the tests run in lays these out as iOS Safari does, so the class is what can be held to.
test.each(['date', 'time', 'datetime-local', 'month', 'week'])('a %s field leaves its box to the stylesheet and brings its icon on a phone', (type) => {
    const { container } = render(<Input type={type} />);
    expect([...classes(container.querySelector('input')?.className ?? '')]).toEqual(expect.arrayContaining(['appearance-none', 'handheld:picker-icon', 'handheld:pr-10']));
});

describe('a date that may be left empty', () => {
    function Until({ initial }: { initial: string }) {
        const [day, setDay] = useState(initial);

        return (
            <>
                <Input type="date" aria-label="Until" emptiable="Until" value={day} onChange={(e) => setDay(e.target.value)} />
                <output>{day === '' ? 'none' : day}</output>
            </>
        );
    }

    test('is emptied by its button, which an empty field does not have', () => {
        render(<Until initial="" />);
        expect(screen.queryByRole('button', { hidden: true })).toBeNull();
        const field = screen.getByLabelText<HTMLInputElement>('Until');
        fireEvent.change(field, { target: { value: '2026-12-27' } });
        expect(screen.getByRole('status').textContent).toBe('2026-12-27');

        fireEvent.click(screen.getByRole('button', { hidden: true }));
        expect(screen.getByRole('status').textContent).toBe('none');
        expect(screen.getByLabelText('Until')).toBe(field);
        expect(field.value).toBe('');
    });

    // The reset of an iPhone's picker goes back to the attribute.
    test('never has its day in the value attribute', () => {
        render(<Until initial="2026-12-01" />);
        const field = screen.getByLabelText<HTMLInputElement>('Until');
        expect(field.value).toBe('2026-12-01');
        expect(field.defaultValue).toBe('');
        fireEvent.change(field, { target: { value: '2026-12-27' } });
        expect(field.value).toBe('2026-12-27');
        expect(field.defaultValue).toBe('');
    });
});
