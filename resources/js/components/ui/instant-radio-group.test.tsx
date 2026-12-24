import { cleanup, fireEvent, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { InstantRadioGroup } from '@/components/ui/instant-radio-group';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

const OPTIONS = [
    { value: 'web', label: 'Everyone on the web' },
    { value: 'members', label: 'All members' },
    { value: 'private', label: 'Only me' },
];

function group(onChoose: (value: string) => void, from = 'members') {
    function Setting() {
        const [value, setValue] = useState(from);
        return (
            <InstantRadioGroup
                legend="Audience"
                name="audience"
                options={OPTIONS}
                value={value}
                onChoose={(next) => {
                    onChoose(next);
                    setValue(next);
                }}
            />
        );
    }
    renderWithProviders(<Setting />);
    screen.getByRole<HTMLInputElement>('radio', { checked: true }).focus();
}

const press = (key: string, init = {}) => fireEvent.keyDown(document.activeElement!, { key, ...init });
const focused = () => (document.activeElement as HTMLInputElement).value;

test('arrow keys walk the choices, around both ends, and choose none', () => {
    const chosen = vi.fn();
    group(chosen);

    const walked = ['ArrowRight', 'ArrowDown', 'ArrowDown', 'ArrowLeft', 'ArrowUp'].map((key) => {
        expect(press(key)).toBe(false);
        return focused();
    });

    expect(walked).toEqual(['private', 'web', 'members', 'web', 'private']);
    expect(chosen).not.toHaveBeenCalled();
    expect(screen.getByRole<HTMLInputElement>('radio', { checked: true }).value).toBe('members');
});

test('Enter chooses the one in focus, once', () => {
    const chosen = vi.fn();
    group(chosen);

    press('ArrowDown');
    press('Enter', { repeat: true });
    expect(chosen).not.toHaveBeenCalled();
    press('Enter');
    press('Enter');

    expect(chosen.mock.calls).toEqual([['private']]);
});

test('a click chooses at once', () => {
    const chosen = vi.fn();
    group(chosen);

    fireEvent.click(screen.getByLabelText('Everyone on the web'));

    expect(chosen.mock.calls).toEqual([['web']]);
});

test('keys that are not the choice\'s own are left to the browser', () => {
    group(vi.fn());

    expect(press('Tab')).toBe(true);
    expect(press('ArrowLeft', { altKey: true })).toBe(true);
    expect(focused()).toBe('members');
});

test('only a choice not yet made says how to make it', () => {
    group(vi.fn());

    const described = screen.getAllByRole<HTMLInputElement>('radio').filter((radio) => radio.hasAttribute('aria-describedby'));
    expect(described.map((radio) => radio.value)).toEqual(['web', 'private']);
});
