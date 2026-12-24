import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { SortableList } from '@/admin/components/sortable-list';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

function List() {
    const [items, setItems] = useState([1, 2, 3].map((id) => ({ id, name: `n${id}` })));
    const move = (from: number, to: number) =>
        setItems((old) => {
            const next = old.filter((_, index) => index !== from);
            next.splice(to, 0, old[from]!);

            return next;
        });

    return (
        <SortableList items={items} nameOf={(item) => item.name} onMove={move}>
            {(item, handle) => (
                <>
                    {handle}
                    {item.name}
                </>
            )}
        </SortableList>
    );
}

const order = () => screen.getAllByRole('listitem').map((row) => row.textContent);

it('is put in order by presses alone, and keeps the buttons and the focus with the row', () => {
    render(<List />);
    expect(screen.queryByRole('button', { name: 'Move down' })).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Move n1' }));
    const down = screen.getByRole('button', { name: 'Move down' });
    down.focus();
    fireEvent.click(down);
    fireEvent.click(down);
    expect(order()).toEqual(['n2', 'n3', 'n1']);
    expect(document.activeElement).toBe(down);

    fireEvent.click(down);
    expect(order()).toEqual(['n2', 'n3', 'n1']);
    fireEvent.click(screen.getByRole('button', { name: 'Move n1' }));
    expect(screen.queryByRole('button', { name: 'Move down' })).toBeNull();
});

it('is put in order with the arrow keys on the handle', () => {
    render(<List />);
    const handle = screen.getByRole('button', { name: 'Move n3' });
    handle.focus();
    fireEvent.keyDown(handle, { key: 'ArrowUp' });
    expect(order()).toEqual(['n1', 'n3', 'n2']);
    expect(document.activeElement).toBe(handle);
});
