import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { OtpInput } from './otp-input';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

function Code({ initial }: { initial: string }) {
    const [value, setValue] = useState(initial);

    return <OtpInput label="Code" value={value} onChange={setValue} />;
}

const boxes = () => screen.getAllByRole<HTMLInputElement>('textbox');
const inTabOrder = () => boxes().map((box) => box.tabIndex === 0);

test('Tab passes over the boxes that cannot hold focus yet', () => {
    render(<Code initial="" />);
    expect(inTabOrder()).toEqual([true, false, false, false, false, false]);

    fireEvent.change(boxes()[0]!, { target: { value: '123' } });

    expect(inTabOrder()).toEqual([true, true, true, true, false, false]);
    expect(document.activeElement).toBe(boxes()[3]);
});

test('every box of a finished code is in the tab order', () => {
    render(<Code initial="123456" />);

    expect(inTabOrder()).toEqual([true, true, true, true, true, true]);
});

test('focus on a box past the first empty one goes to the empty one', () => {
    render(<Code initial="12" />);

    boxes()[5]!.focus();

    expect(document.activeElement).toBe(boxes()[2]);
});
