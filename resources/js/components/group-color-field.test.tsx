import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import type { IdentityColor } from '@/components/sections/identity-visual';
import { fakeT } from '@/lib/test-i18n';
import { GroupColorField } from './group-color-field';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
afterEach(cleanup);

function Host({ onChange }: { onChange: (color: IdentityColor | null) => void }) {
    const [value, setValue] = useState<IdentityColor | null>(null);

    return <GroupColorField name="Hikers" value={value} onChange={(color) => { setValue(color); onChange(color); }} />;
}

test('a color is picked by its name, sent by its name and taken back', () => {
    const onChange = vi.fn();
    render(<Host onChange={onChange} />);
    const isOn = (name: string) => (screen.getByRole('radio', { name }) as HTMLInputElement).checked;
    expect(isOn('None')).toBe(true);

    fireEvent.click(screen.getByRole('radio', { name: 'Green' }));
    expect([isOn('Green'), isOn('None')]).toEqual([true, false]);
    fireEvent.click(screen.getByRole('radio', { name: 'None' }));
    expect(onChange.mock.calls).toEqual([['green'], [null]]);
});
