import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import ThemeSettingsPage from './theme-settings';

vi.mock('@/lib/i18n', () => ({ useT: () => (text: string) => text }));
vi.mock('@/lib/use-unsaved-guard', () => ({ useUnsavedGuard: () => {} }));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
        usePage: () => ({ props: { imageUpload: { accept: 'image/png', shrink: null } } }),
        useForm: () => {
            const [data, setData] = useState({});

            return { data, setData, processing: false, errors: {} };
        },
    };
});

const frame = (theme: string) => ({ theme, frames: [{ label: null, title: `header of ${theme}`, height: 48, html: '' }] });

afterEach(cleanup);

test('the header is shown under the theme chosen, before it is saved', () => {
    render(
        <ThemeSettingsPage
            title="Theme"
            url="/admin/theme-settings"
            note={null}
            links={[]}
            sections={[
                {
                    title: null,
                    description: null,
                    fields: [
                        {
                            kind: 'choice',
                            name: 'classic_theme',
                            label: 'Theme',
                            help: null,
                            partOf: null,
                            link: null,
                            value: 'plain',
                            options: [
                                { value: 'plain', label: 'Plain' },
                                { value: 'sky', label: 'Sky' },
                            ],
                        },
                    ],
                },
            ]}
            logo={{ label: 'Logo', stored: false, headers: [frame('plain'), frame('sky')] }}
        />,
    );
    expect(screen.getByTitle('header of plain')).toBeTruthy();

    fireEvent.click(screen.getByRole('radio', { name: 'Sky' }));

    expect(screen.getByTitle('header of sky')).toBeTruthy();
    expect(screen.queryByTitle('header of plain')).toBeNull();
});
