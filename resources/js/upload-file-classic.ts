const strings = JSON.parse(document.getElementById('upload-file-strings')?.textContent ?? '{}') as { copied?: string; failed?: string };

for (const input of document.querySelectorAll<HTMLInputElement>('input[data-select-on-focus]')) {
    input.addEventListener('focus', () => input.select());
}

// The clipboard is a secure-context API, so the button stays hidden where it would do nothing.
if (typeof navigator.clipboard?.writeText === 'function') {
    for (const button of document.querySelectorAll<HTMLButtonElement>('button[data-copy-url]')) {
        button.hidden = false;
        button.addEventListener('click', () => {
            const status = button.parentElement?.querySelector('.copyStatus');
            void navigator.clipboard.writeText(button.dataset.copyUrl ?? '').then(
                () => status && (status.textContent = strings.copied ?? ''),
                () => status && (status.textContent = strings.failed ?? ''),
            );
        });
    }
}

for (const form of document.querySelectorAll<HTMLFormElement>('form[data-confirm]')) {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm ?? '')) {
            event.preventDefault();
        }
    });
}
